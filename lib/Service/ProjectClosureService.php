<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\PackageMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShare;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\ReviewMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Pdf\SimplePdf;
use OCA\BimCde\Workflow\FileCopier;
use OCA\BimCde\Workflow\PackageStateMachine as Packages;
use OCA\BimCde\Workflow\StateFormatter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Share\IManager as IShareManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Encerramento da obra (etapa 5.6; ISO 19650-1 §12.7). Só o administrador, e só sem trabalho em aberto
 * (pedidos de revisão e pacotes em andamento): o fluxo não deixa nada pela metade.
 *
 * Passos (cada um registrado em `settings.closure`, para poder ser retomado se algo falhar):
 * 1. `status = closed`: o fluxo recusa qualquer escrita nova (revisão, pacote, arquivamento…);
 * 2. **compartilhamentos só leitura**: todos os shares nativos da obra passam a `READ`, e o reparo
 *    (`bimcde:repair`) passa a esperar exatamente isso numa obra encerrada. Para uma obra legada
 *    mascarada a máscara já faz o mesmo;
 * 3. **WIP arquivado**: o conteúdo de cada pasta de trabalho é **copiado** (com conferência de SHA-256)
 *    para `03_ARQUIVADO/_WIP/<EQUIPE>/`; o WIP original fica onde está, só que somente leitura;
 * 4. **relatório final** em PDF, em `00_GESTAO`, no idioma dos documentos da obra: o resumo e a lista de
 *    contêineres com estado, revisão e SHA-256.
 *
 * Chamar `close()` de novo numa obra já encerrada refaz só os passos que ficaram pendentes.
 */
class ProjectClosureService {
	/** Limites do arquivamento do WIP, para uma pasta fora do normal não prender a requisição. */
	private const MAX_FILES = 20000;
	private const MAX_DEPTH = 30;
	private const MAX_REASON = 1000;

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly ReviewMapper $reviewRows,
		private readonly PackageMapper $packages,
		private readonly TeamMapper $teams,
		private readonly ProjectShareMapper $projectShares,
		private readonly ProjectAccessService $access,
		private readonly StructureBuilder $builder,
		private readonly ProjectService $projectService,
		private readonly StateFormatter $formatter,
		private readonly FileCopier $copier,
		private readonly AuditService $audit,
		private readonly IShareManager $shares,
		private readonly IUserManager $users,
		private readonly ITimeFactory $time,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * O que impede o encerramento e a situação atual.
	 *
	 * @return array{canClose: bool, closed: bool, blockers: list<string>, counts: array<string, int>, closure: ?array<string, mixed>}
	 * @throws \OCA\BimCde\Exception\AccessDeniedException se não é administrador
	 */
	public function readiness(Project $project, string $uid): array {
		$this->access->assertRole($uid, $project->getId(), Role::Admin);
		$closed = $project->getStatus() !== Project::STATUS_ACTIVE;
		$counts = ['wip' => 0, 'shared' => 0, 'published' => 0, 'archived' => 0];
		foreach ($this->containers->findByProject($project->getId()) as $c) {
			$counts[$c->getState()] = ($counts[$c->getState()] ?? 0) + 1;
		}
		return [
			'canClose' => !$closed && $this->blockers($project) === [],
			'closed' => $closed,
			'blockers' => $closed ? [] : $this->blockers($project),
			'counts' => $counts,
			'closure' => $this->closure($project),
		];
	}

	/**
	 * Encerra a obra (ou conclui o que ficou pendente de um encerramento anterior).
	 *
	 * @return array{project: Project, warnings: list<string>, complete: bool}
	 * @throws \OCA\BimCde\Exception\AccessDeniedException se não é administrador
	 * @throws ProjectException CONFLICT (trabalho em aberto, ou a obra já está encerrada por inteiro), INVALID
	 */
	public function close(Project $project, string $uid, string $reason = ''): array {
		$this->access->assertRole($uid, $project->getId(), Role::Admin);
		$reason = trim($reason);
		if (mb_strlen($reason) > self::MAX_REASON) {
			throw new ProjectException($this->l->t('A text is longer than the allowed limit.'), ProjectException::INVALID);
		}
		if ($project->getStatus() === Project::STATUS_ACTIVE) {
			$blockers = $this->blockers($project);
			if ($blockers !== []) {
				throw new ProjectException($this->l->t('The project cannot be closed yet: %s', [implode('; ', $blockers)]), ProjectException::CONFLICT);
			}
			$project->setStatus(Project::STATUS_CLOSED);
			$closure = ['closed_at' => $this->time->getTime(), 'closed_by' => $uid, 'reason' => $reason === '' ? null : $reason, 'shares' => false, 'wip' => false, 'report' => null];
			$this->saveClosure($project, $closure);
			$this->audit->log($project->getId(), $uid, 'project.closed', 'project', (string)$project->getId(), ['reason' => $reason === '' ? null : $reason]);
		} elseif ($this->isComplete($project)) {
			throw new ProjectException($this->l->t('The project is already closed.'), ProjectException::CONFLICT);
		}

		$closure = $this->closure($project) ?? ['closed_at' => $this->time->getTime(), 'closed_by' => $uid, 'reason' => null, 'shares' => false, 'wip' => false, 'report' => null];
		$legacy = $project->getMode() === Project::MODE_LEGACY;
		$warnings = [];
		$steps = [
			'shares' => fn () => $this->readOnlyShares($project),
			'wip' => fn () => $this->archiveWip($project),
			'report' => fn () => $this->finalReport($project, $closure),
		];
		foreach ($steps as $key => $run) {
			if ($legacy) {
				// obra legada: sem estrutura ISO; a máscara já deixa tudo só leitura
				$closure[$key] = true;
				continue;
			}
			if (($closure[$key] ?? false) !== false && $closure[$key] !== null) {
				continue;
			}
			try {
				$closure[$key] = $run();
			} catch (Throwable $e) {
				$this->logger->error('bimcde: closing step "' . $key . '" failed for project ' . $project->getId(), ['app' => Application::APP_ID, 'exception' => $e]);
				$this->audit->log($project->getId(), $uid, 'project.close_step_failed', 'project', (string)$project->getId(), ['step' => $key]);
				$warnings[] = $this->stepMessage($key);
			}
		}
		$this->saveClosure($project, $closure);
		$complete = $this->isComplete($project);
		if ($complete) {
			$this->audit->log($project->getId(), $uid, 'project.close_completed', 'project', (string)$project->getId(), []);
		}
		return ['project' => $project, 'warnings' => $warnings, 'complete' => $complete];
	}

	private function stepMessage(string $key): string {
		return match ($key) {
			'shares' => $this->l->t('The shares could not be switched to read-only. Run the close action again or use occ bimcde:repair.'),
			'wip' => $this->l->t('The work in progress could not be archived completely. Run the close action again.'),
			default => $this->l->t('The final report could not be created. Run the close action again.'),
		};
	}

	/** @return list<string> */
	private function blockers(Project $project): array {
		$out = [];
		$reviews = count($this->reviewRows->findByProject($project->getId(), ['freezing', 'pending', 'approving']));
		if ($reviews > 0) {
			$out[] = $this->l->n('%n review request is still open', '%n review requests are still open', $reviews);
		}
		$pkgs = count($this->packages->findByProject($project->getId(), [Packages::SUBMITTED, Packages::AUTHORIZED, Packages::ACCEPTING]));
		if ($pkgs > 0) {
			$out[] = $this->l->n('%n delivery package is still open', '%n delivery packages are still open', $pkgs);
		}
		return $out;
	}

	// ---------------------------------------------------------------------------------------------
	// Passos
	// ---------------------------------------------------------------------------------------------

	/** Todos os compartilhamentos nativos da obra passam a só leitura. */
	private function readOnlyShares(Project $project): bool {
		foreach ($this->projectShares->findByProject($project->getId()) as $row) {
			if ($row->getNcShareId() === null) {
				continue;
			}
			try {
				$share = $this->shares->getShareById('ocinternal:' . $row->getNcShareId());
			} catch (Throwable) {
				continue; // sem o share nativo não há o que travar (o reparo o recria só leitura)
			}
			if ($share->getPermissions() !== Permission::READ) {
				$share->setPermissions(Permission::READ);
				$this->shares->updateShare($share);
			}
			if ($row->getPermissions() !== Permission::READ) {
				$row->setPermissions(Permission::READ);
				$this->projectShares->update($row);
			}
		}
		return true;
	}

	/** Copia o conteúdo de cada pasta de WIP para `03_ARQUIVADO/_WIP/<EQUIPE>/`. */
	private function archiveWip(Project $project): bool {
		$root = $this->builder->projectRoot($project);
		$template = $this->projectService->templateOf($project);
		$archive = $root->nodeExists($template->root . '/' . $template->areas['archived']) ? $root->get($template->root . '/' . $template->areas['archived']) : null;
		if (!$archive instanceof Folder) {
			throw new \RuntimeException('The archive area is missing');
		}
		$wipRoot = $this->builder->ensureFolder($archive, ArchiveService::WIP_FOLDER);
		$count = 0;
		foreach ($this->teams->findByProject($project->getId()) as $team) {
			$path = $this->builder->relativePathFor($template, ProjectShare::KIND_WIP, $team);
			$src = $root->nodeExists($path) ? $root->get($path) : null;
			if (!$src instanceof Folder) {
				continue;
			}
			$this->copyTree($src, $this->builder->ensureFolder($wipRoot, $team->getCode()), $count, 0);
		}
		return true;
	}

	private function copyTree(Folder $src, Folder $dst, int &$count, int $depth): void {
		if ($depth > self::MAX_DEPTH) {
			throw new \RuntimeException('The work-in-progress folder is nested too deeply');
		}
		foreach ($src->getDirectoryListing() as $node) {
			$name = $node->getName();
			if ($node instanceof Folder) {
				$this->copyTree($node, $this->builder->ensureFolder($dst, $name), $count, $depth + 1);
				continue;
			}
			if (!$node instanceof File) {
				continue;
			}
			if (++$count > self::MAX_FILES) {
				throw new \RuntimeException('The work-in-progress folder has too many files');
			}
			$sha = $this->copier->hash($node)['sha256'];
			if ($dst->nodeExists($name)) {
				$existing = $dst->get($name);
				if ($existing instanceof File && $this->copier->hash($existing)['sha256'] === $sha) {
					continue; // já copiado numa tentativa anterior
				}
				$existing->delete();
			}
			$copy = $this->copier->copy($node, $dst, $name);
			if ($copy['sha256'] !== $sha) {
				$copy['file']->delete();
				throw new \RuntimeException('The archived copy does not match its source');
			}
		}
	}

	/**
	 * Relatório final em PDF, em `00_GESTAO`.
	 *
	 * @param array<string, mixed> $closure
	 * @return int o id do arquivo
	 */
	private function finalReport(Project $project, array $closure): int {
		$template = $this->projectService->templateOf($project);
		$root = $this->builder->projectRoot($project);
		$folder = $root->nodeExists($template->root . '/' . $template->areas['mgmt']) ? $root->get($template->root . '/' . $template->areas['mgmt']) : null;
		if (!$folder instanceof Folder) {
			throw new \RuntimeException('The management area is missing');
		}
		$settings = $project->getSettings();
		$lang = is_array($settings) && is_string($settings['document_language'] ?? null) ? $settings['document_language'] : $template->language;
		$l = $this->l10nFactory->get(Application::APP_ID, $lang);
		$pdf = new SimplePdf($l->t('Final report') . ' - ' . $project->getCode(), $project->getCode() . ' - ' . $project->getName());
		$pdf->heading($l->t('Final report'), 15.0);
		$pdf->text($l->t('Project') . ': ' . $project->getCode() . ' - ' . $project->getName(), 10.0);
		$by = $this->users->get((string)($closure['closed_by'] ?? ''))?->getDisplayName() ?? $l->t('Removed user');
		$pdf->text($l->t('Closed by') . ': ' . $by . ' - ' . gmdate('Y-m-d H:i', (int)($closure['closed_at'] ?? $this->time->getTime())) . ' UTC', 10.0);
		if (is_string($closure['reason'] ?? null) && $closure['reason'] !== '') {
			$pdf->text($l->t('Reason') . ': ' . $closure['reason'], 10.0);
		}
		$pdf->text($l->t('Codes and dates in the language of the project documents') . ': ' . $lang, 8.0);

		$containers = $this->containers->findByProject($project->getId());
		$counts = [];
		foreach ($containers as $c) {
			$counts[$c->getState()] = ($counts[$c->getState()] ?? 0) + 1;
		}
		$pdf->heading($l->t('Summary'));
		foreach ([ContainerState::Wip, ContainerState::Shared, ContainerState::Published, ContainerState::Archived] as $st) {
			$pdf->text($this->formatter->name($st, $l) . ': ' . ($counts[$st->value] ?? 0), 9.0);
		}

		$pdf->heading($l->t('Containers'));
		$teams = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$teams[$t->getId()] = $t->getCode();
		}
		$w = [34, 8, 4, 64];
		$pdf->row([$l->t('Container ID'), $l->t('Status'), $l->t('Team'), 'SHA-256'], $w, 7.0, true);
		$pdf->rule();
		foreach ($containers as $c) {
			$pdf->row([$c->getContainerId(), $this->formatter->code(new RevisionState(ContainerState::from($c->getState()), $c->getSharedRev(), $c->getPublishedRev(), $c->getWipVersion(), $c->getArchivedRev()), $l), $teams[$c->getTeamId()] ?? '?', $this->lastSha($c) ?? '-'], $w, 7.0);
		}
		$pdf->gap(10.0);
		if ($pdf->hadReplacements()) {
			$pdf->text($l->t('Some characters of this report are outside the alphabet of the PDF and were replaced by "?". The records in the CDE keep the original text.'), 7.0, true);
		}
		$pdf->text($l->t('Generated from the CDE records; the checksums identify the exact files that were decided.'), 7.0);

		$name = $project->getCode() . '-final-report.pdf';
		$content = $pdf->output();
		if ($folder->nodeExists($name)) {
			$node = $folder->get($name);
			if (!$node instanceof File) {
				throw new \RuntimeException('A folder has the name of the final report');
			}
			$node->putContent($content);
		} else {
			$node = $folder->newFile($name, $content);
		}
		return $node->getId();
	}

	/** O SHA-256 da última decisão que registrou um arquivo (arquivado, publicado ou aprovado). */
	private function lastSha(Container $c): ?string {
		foreach ($this->revisions->findByContainer($c->getId()) as $r) {
			if ($r->getSha256() !== null && in_array($r->getDecision(), ['archived', 'accepted', 'approved'], true)) {
				return $r->getSha256();
			}
		}
		return null;
	}

	// ---------------------------------------------------------------------------------------------
	// Apoio
	// ---------------------------------------------------------------------------------------------

	/** @return ?array<string, mixed> */
	private function closure(Project $project): ?array {
		$s = $project->getSettings();
		return is_array($s) && is_array($s['closure'] ?? null) ? $s['closure'] : null;
	}

	/** @param array<string, mixed> $closure */
	private function saveClosure(Project $project, array $closure): void {
		$settings = is_array($project->getSettings()) ? $project->getSettings() : [];
		$settings['closure'] = $closure;
		$project->setSettings($settings);
		$this->projects->update($project);
	}

	private function isComplete(Project $project): bool {
		$c = $this->closure($project);
		if ($c === null) {
			return true; // encerrada por outro caminho (importação, banco): nada a refazer
		}
		return ($c['shares'] ?? false) !== false && ($c['wip'] ?? false) !== false && ($c['report'] ?? null) !== null && $c['report'] !== false;
	}
}
