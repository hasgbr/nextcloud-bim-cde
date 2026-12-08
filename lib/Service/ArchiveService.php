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
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\PackageItemMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ReviewMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\ProjectTemplate;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Workflow\FileCopier;
use OCA\BimCde\Workflow\RevisionCalculator;
use OCA\BimCde\Workflow\StateFormatter;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arquivamento explícito e prazo de retenção (etapa 5.6; ISO 19650-1 §12.7, PR 1015 §6.2).
 *
 * **Arquivar** um contêiner (só o administrador, em qualquer estado):
 * - as cópias vigentes em `01_COMPARTILHADO` e `02_PUBLICADO` passam, **por renomeação** (mesmo
 *   armazenamento: o id do arquivo, as versões e o histórico ficam), para
 *   `03_ARQUIVADO/<EQUIPE>/<ID>/<C..|P..>/`, depois de conferir o SHA-256 contra o registro da decisão;
 * - um contêiner que ainda só tem WIP guarda uma **cópia** do arquivo em `<A00>`; o WIP é do usuário e
 *   fica onde está;
 * - o estado passa a Arquivado numa transação com a linha imutável `archived` no histórico; se a troca de
 *   estado perde uma corrida (outra decisão mudou o contêiner), as renomeações são desfeitas;
 * - um contêiner com revisão ou pacote em andamento não é arquivado (409).
 *
 * **Retenção** é informativa: o prazo (anos, por obra) conta a partir da data do arquivamento, e o app só
 * avisa — nada é apagado automaticamente.
 */
class ArchiveService {
	/** Pasta, em `03_ARQUIVADO`, das cópias do WIP feitas no encerramento da obra. */
	public const WIP_FOLDER = '_WIP';
	public const RETENTION_MAX_YEARS = 100;
	/** Quantos dias antes do vencimento o prazo passa a ser "perto de vencer". */
	public const WARN_DAYS = 90;
	private const MAX_REASON = 1000;

	public function __construct(
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly ReviewMapper $reviewRows,
		private readonly PackageItemMapper $packageItems,
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly ProjectAccessService $access,
		private readonly StructureBuilder $builder,
		private readonly ProjectService $projectService,
		private readonly RevisionCalculator $calculator,
		private readonly StateFormatter $formatter,
		private readonly FileCopier $copier,
		private readonly ContainerTagger $tagger,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	// ---------------------------------------------------------------------------------------------
	// Arquivar um contêiner
	// ---------------------------------------------------------------------------------------------

	/**
	 * @throws \OCA\BimCde\Exception\AccessDeniedException se não é administrador
	 * @throws ProjectException CONFLICT (já arquivado, revisão ou pacote em andamento, arquivo que não
	 *                          confere com o registro), NOT_FOUND, INVALID
	 */
	public function archiveContainer(Project $project, string $uid, int $id, string $reason = ''): Container {
		$this->assertWorkflow($project);
		$this->access->assertRole($uid, $project->getId(), Role::Admin);
		$reason = trim($reason);
		if (mb_strlen($reason) > self::MAX_REASON) {
			throw new ProjectException($this->l->t('A text is longer than the allowed limit.'), ProjectException::INVALID);
		}
		$c = $this->container($project, $id);
		if ($c->getState() === ContainerState::Archived->value) {
			throw new ProjectException($this->l->t('This container is already archived.'), ProjectException::CONFLICT);
		}
		if ($this->reviewRows->findOpenByContainer($c->getId()) !== null) {
			throw new ProjectException($this->l->t('This container has a review request in progress. Decide it first.'), ProjectException::CONFLICT);
		}
		if ($this->packageItems->findOpenByContainer($c->getId()) !== null) {
			throw new ProjectException($this->l->t('This container is in a delivery package that has not been decided yet. Wait for the decision or reject the package first.'), ProjectException::CONFLICT);
		}
		$root = $this->builder->projectRoot($project);
		$template = $this->projectService->templateOf($project);
		$team = $this->teams->find($c->getTeamId());
		$plan = $this->plan($project, $c, $root);
		$from = $c->getState();
		$next = $this->calculator->archive($this->stateOf($c));

		$comp = new Compensation($this->logger);
		$archivedFileId = null;
		$sha = null;
		$size = null;
		try {
			foreach ($plan as $key => $step) {
				$dir = $this->builder->ensureFolder($this->builder->ensureFolder($this->teamFolder($root, $template, 'archived', $team), $c->getContainerId()), $this->folderName($project, $template, $step['kind'], $step['rev']));
				$name = $step['file']->getName();
				$node = null;
				if ($dir->nodeExists($name)) {
					$existing = $dir->get($name);
					if (!$existing instanceof File || $this->copier->hash($existing)['sha256'] !== $step['sha']) {
						throw new ProjectException($this->l->t('The archive already holds a different file for this revision. Nothing was archived.'), ProjectException::CONFLICT);
					}
					if ($step['move']) {
						$step['file']->delete(); // a cópia arquivada já está lá e confere
					}
					$node = $existing;
				} elseif ($step['move']) {
					$origin = $step['file']->getPath();
					$moved = $step['file']->move($dir->getPath() . '/' . $name);
					$comp->add('move back ' . $step['kind'], static function () use ($moved, $origin): void {
						$moved->move($origin);
					});
					$node = $moved;
				} else {
					$copy = $this->copier->copy($step['file'], $dir, $name);
					$node = $copy['file'];
					$comp->add('remove archive copy', static function () use ($node): void {
						$node->delete();
					});
					if ($copy['sha256'] !== $step['sha']) {
						throw new ProjectException($this->l->t('The file changed while it was being archived. Nothing was archived.'), ProjectException::CONFLICT);
					}
				}
				$archivedFileId = $node->getId();
				$sha = $step['sha'];
				$size = $node->getSize();
				$plan[$key]['node'] = $node;
			}
			$this->commitArchive($project, $c, $from, $next, $uid, $reason, $archivedFileId, $sha, $size);
		} catch (Throwable $e) {
			$failed = $comp->rollback();
			if ($failed !== []) {
				$this->audit->log($project->getId(), $uid, 'archive.rollback_incomplete', 'container', (string)$c->getId(), ['steps' => $failed]);
			}
			if ($e instanceof ProjectException) {
				throw $e;
			}
			$this->logger->error('bimcde: could not archive container ' . $c->getId(), ['app' => Application::APP_ID, 'exception' => $e]);
			throw new ProjectException($this->l->t('The container could not be archived. Nothing was changed; see the server log.'), ProjectException::FAILED, $e);
		}
		foreach ($plan as $step) {
			if (isset($step['node'])) {
				$this->tagger->tag($step['node']->getId(), ContainerState::Archived);
			}
		}
		return $this->containers->find($c->getId());
	}

	/**
	 * O que será arquivado, já conferido contra o registro: as cópias vigentes (compartilhada e publicada),
	 * ou a cópia do WIP quando o contêiner ainda não passou da fase de trabalho.
	 *
	 * @return list<array{kind: string, rev: int, file: File, sha: string, move: bool, node?: File}>
	 */
	private function plan(Project $project, Container $c, Folder $root): array {
		$history = $this->revisions->findByContainer($c->getId());
		$plan = [];
		$specs = [
			['shared', $c->getFileidShared(), $c->getSharedRev(), 'approved', ContainerState::Shared->value],
			['published', $c->getFileidPublished(), $c->getPublishedRev(), 'accepted', ContainerState::Published->value],
		];
		foreach ($specs as [$kind, $fileid, $rev, $decision, $state]) {
			if ($fileid === null || $rev < 1) {
				continue;
			}
			$file = $root->getFirstNodeById($fileid);
			if (!$file instanceof File) {
				$this->audit->log($project->getId(), null, 'archive.file_missing', 'container', (string)$c->getId(), ['kind' => $kind, 'fileid' => $fileid]);
				continue;
			}
			$sha = $this->copier->hash($file)['sha256'];
			$recorded = $this->recorded($history, $decision, $state, $rev);
			if ($recorded !== null && $recorded->getSha256() !== $sha) {
				$this->audit->log($project->getId(), null, 'archive.integrity_mismatch', 'container', (string)$c->getId(), ['kind' => $kind, 'revision' => $rev, 'expected' => $recorded->getSha256(), 'found' => $sha]);
				throw new ProjectException($this->l->t('The file of the container %s does not match its recorded checksum. Nothing was archived.', [$c->getContainerId()]), ProjectException::CONFLICT);
			}
			$plan[] = ['kind' => $kind, 'rev' => $rev, 'file' => $file, 'sha' => $sha, 'move' => true];
		}
		if ($plan === [] && $c->getFileidWip() !== null) {
			$file = $root->getFirstNodeById($c->getFileidWip());
			if ($file instanceof File) {
				$plan[] = ['kind' => 'wip', 'rev' => 0, 'file' => $file, 'sha' => $this->copier->hash($file)['sha256'], 'move' => false];
			}
		}
		return $plan;
	}

	/** @param list<ContainerRevision> $history */
	private function recorded(array $history, string $decision, string $state, int $rev): ?ContainerRevision {
		foreach ($history as $r) {
			if ($r->getDecision() === $decision && $r->getState() === $state && $r->getRevNumber() === $rev) {
				return $r;
			}
		}
		return null;
	}

	/** A troca de estado, a linha imutável e a auditoria valem juntas ou não valem. */
	private function commitArchive(Project $project, Container $c, string $from, RevisionState $next, string $uid, string $reason, ?int $fileId, ?string $sha, ?int $size): void {
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			if (!$this->containers->claimState($c->getId(), $from, ContainerState::Archived->value, $c->getSharedRev(), $c->getPublishedRev())) {
				throw new ProjectException($this->l->t('The container changed while it was being archived. Nothing was archived.'), ProjectException::CONFLICT);
			}
			$fresh = $this->containers->find($c->getId());
			$r = new ContainerRevision();
			$r->setContainerId($c->getId());
			$r->setState(ContainerState::Archived->value);
			$r->setRevNumber($next->archivedRev);
			$r->setVersionNumber(0);
			$r->setFileid($fileId);
			$r->setSha256($sha);
			$r->setSize($size);
			$r->setActorUid($uid);
			$r->setDecidedAt($now);
			$r->setDecision('archived');
			$r->setComment($reason === '' ? null : $reason);
			$r->setChecklistResult(null);
			$this->revisions->insert($r);
			$fresh->setArchivedRev($next->archivedRev);
			$fresh->setUpdatedAt($now);
			$fresh->setUpdatedBy($uid);
			$this->containers->update($fresh);
			$this->audit->log($project->getId(), $uid, 'container.archived', 'container', (string)$c->getId(), ['container' => $c->getContainerId(), 'from' => $from, 'revision' => $next->archivedRev]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	// ---------------------------------------------------------------------------------------------
	// Retenção
	// ---------------------------------------------------------------------------------------------

	/** Prazo de retenção da obra, em anos (0 = sem prazo definido). */
	public static function retentionYears(Project $project): int {
		$s = $project->getSettings();
		$v = is_array($s) ? ($s['retention_years'] ?? 0) : 0;
		return is_int($v) && $v >= 0 && $v <= self::RETENTION_MAX_YEARS ? $v : 0;
	}

	/**
	 * Define o prazo de retenção (anos; 0 retira o prazo). Só informativo.
	 *
	 * @throws \OCA\BimCde\Exception\AccessDeniedException se não é administrador
	 * @throws ProjectException INVALID
	 */
	public function setRetention(Project $project, string $uid, int $years): Project {
		$this->access->assertRole($uid, $project->getId(), Role::Admin);
		if ($years < 0 || $years > self::RETENTION_MAX_YEARS) {
			throw new ProjectException($this->l->t('The retention period must be between 0 and %d years.', [self::RETENTION_MAX_YEARS]), ProjectException::INVALID);
		}
		$before = self::retentionYears($project);
		$settings = is_array($project->getSettings()) ? $project->getSettings() : [];
		if ($years === 0) {
			unset($settings['retention_years']);
		} else {
			$settings['retention_years'] = $years;
		}
		$project->setSettings($settings);
		$project = $this->projects->update($project);
		$this->audit->log($project->getId(), $uid, 'project.retention_set', 'project', (string)$project->getId(), ['from' => $before, 'to' => $years]);
		return $project;
	}

	/**
	 * Situação da retenção: os contêineres arquivados, com a data do arquivamento, o vencimento e a
	 * situação (`ok`, `expiring` = vence em até 90 dias, `expired`). Sem prazo definido, `expiresAt` é nulo.
	 *
	 * @return array{years: int, warnDays: int, expiring: int, expired: int, items: list<array<string, mixed>>}
	 * @throws \OCA\BimCde\Exception\AccessDeniedException se não é administrador nem parte líder
	 */
	public function retention(Project $project, string $uid, ?int $now = null): array {
		$this->access->assertRole($uid, $project->getId(), Role::Admin, Role::Lead);
		$now ??= $this->time->getTime();
		$years = self::retentionYears($project);
		$archived = array_values(array_filter($this->containers->findByProject($project->getId()), static fn (Container $c) => $c->getState() === ContainerState::Archived->value));
		$when = $this->revisions->latestByDecision(array_map(static fn (Container $c) => $c->getId(), $archived), 'archived');
		$teams = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$teams[$t->getId()] = $t;
		}
		$items = [];
		$expiring = 0;
		$expired = 0;
		foreach ($archived as $c) {
			$at = isset($when[$c->getId()]) ? $when[$c->getId()]->getDecidedAt() : $c->getUpdatedAt();
			$exp = $years > 0 ? (new \DateTimeImmutable('@' . $at))->modify('+' . $years . ' years')->getTimestamp() : null;
			$status = 'ok';
			if ($exp !== null && $exp <= $now) {
				$status = 'expired';
				$expired++;
			} elseif ($exp !== null && $exp - $now <= self::WARN_DAYS * 86400) {
				$status = 'expiring';
				$expiring++;
			}
			$items[] = [
				'id' => $c->getId(),
				'containerId' => $c->getContainerId(),
				'title' => $c->getTitle(),
				'teamCode' => ($teams[$c->getTeamId()] ?? null)?->getCode(),
				'archivedAt' => $at,
				'expiresAt' => $exp,
				'status' => $status,
			];
		}
		usort($items, static fn (array $a, array $b) => [$a['expiresAt'] ?? PHP_INT_MAX, $a['containerId']] <=> [$b['expiresAt'] ?? PHP_INT_MAX, $b['containerId']]);
		return ['years' => $years, 'warnDays' => self::WARN_DAYS, 'expiring' => $expiring, 'expired' => $expired, 'items' => $items];
	}

	// ---------------------------------------------------------------------------------------------
	// Apoio
	// ---------------------------------------------------------------------------------------------

	/** @throws ProjectException */
	private function assertWorkflow(Project $project): void {
		if ($project->getMode() === Project::MODE_LEGACY) {
			throw new ProjectException($this->l->t('The delivery workflow is not available in legacy projects. Migrate the project to the ISO structure first.'), ProjectException::INVALID);
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project is closed.'), ProjectException::CONFLICT);
		}
	}

	/** @throws ProjectException NOT_FOUND */
	private function container(Project $project, int $id): Container {
		try {
			$c = $this->containers->find($id);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Container not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($c->getProjectId() !== $project->getId()) {
			throw new ProjectException($this->l->t('Container not found.'), ProjectException::NOT_FOUND);
		}
		return $c;
	}

	private function stateOf(Container $c): RevisionState {
		return new RevisionState(ContainerState::from($c->getState()), $c->getSharedRev(), $c->getPublishedRev(), $c->getWipVersion(), $c->getArchivedRev());
	}

	/** @throws \RuntimeException se a pasta da equipe não existe */
	private function teamFolder(Folder $root, ProjectTemplate $template, string $area, Team $team): Folder {
		$path = $template->root . '/' . $template->areas[$area] . '/' . $team->getCode();
		$node = $root->nodeExists($path) ? $root->get($path) : null;
		if (!$node instanceof Folder) {
			throw new \RuntimeException('The team folder of the ' . $area . ' area is missing');
		}
		return $node;
	}

	/** Nome da pasta da cópia arquivada (`C03`, `P02` ou `A00`), no idioma dos documentos da obra. */
	private function folderName(Project $project, ProjectTemplate $template, string $kind, int $rev): string {
		$settings = $project->getSettings();
		$lang = is_array($settings) && is_string($settings['document_language'] ?? null) ? $settings['document_language'] : $template->language;
		$l = $this->l10nFactory->get(Application::APP_ID, $lang);
		return match ($kind) {
			'shared' => $this->formatter->code(new RevisionState(ContainerState::Shared, $rev), $l),
			'published' => $this->formatter->code(new RevisionState(ContainerState::Published, $rev, $rev), $l),
			default => $this->formatter->code(new RevisionState(ContainerState::Archived, 0, 0, 0, $rev), $l),
		};
	}
}
