<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\ProjectTemplate;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Notification\NotificationSender;
use OCA\BimCde\Notification\Recipients;
use OCA\BimCde\Workflow\FileCopier;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\Node;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Verificação de integridade das áreas controladas (etapa 5.11; R-02 e R-09): detecta adulteração ou divergência
 * nas cópias vigentes de cada contêiner (compartilhada e publicada, mesmo depois de arquivadas, porque o
 * arquivamento é por renomeação e o id do arquivo se mantém) e arquivos "órfãos" nas áreas controladas.
 *
 * Para cada cópia vigente o registro imutável (`container_revisions`) tem tamanho e SHA-256 da decisão. A
 * verificação confere: o arquivo existe (`missing`), o tamanho (`size_mismatch`, só quando o SHA não foi lido) e o
 * SHA-256 lido do **armazenamento** (`hash_mismatch`). Ler tudo todo dia é caro; a execução diária lê o SHA de
 * uma amostra determinística (10%, que muda a cada dia) e de tudo o que mudou desde a última execução (`mtime`);
 * `--full` lê tudo. Arquivos alterados há menos de `GRACE` segundos ficam para a próxima execução (uma aprovação
 * em andamento troca arquivo e registro em passos), e são contados como `deferred`.
 *
 * Órfão: arquivo em `01_COMPARTILHADO/<EQ>` ou `02_PUBLICADO/<EQ>` que nenhum contêiner referencia, ou pasta de ID
 * em `03_ARQUIVADO/<EQ>` sem contêiner. As cópias arquivadas de revisões **antigas** (feitas na aprovação seguinte)
 * não têm SHA no registro de decisões, só na auditoria: aqui só se confere que o contêiner existe.
 *
 * Divergência nova → auditoria `integrity.failed`, notificação aos administradores da obra e aviso na barra
 * lateral dos arquivos afetados; a volta ao normal grava `integrity.recovered`. Nada é consertado: restaurar de
 * versão, lixeira ou backup é decisão de quem opera (runbook).
 */
class IntegrityService {
	public const MISSING = 'missing';
	public const SIZE = 'size_mismatch';
	public const HASH = 'hash_mismatch';
	public const ORPHAN = 'orphan';
	public const NO_RECORD = 'no_record';
	public const FOLDER_MISSING = 'folder_missing';

	/** Percentual diário de arquivos cujo SHA-256 é relido além dos alterados. */
	public const SAMPLE_PERCENT = 10;
	/** Segundos: arquivos mexidos há menos que isso ficam para a próxima execução. */
	public const GRACE = 1800;
	public const MAX_PROBLEMS = 100;
	public const MAX_CONTAINERS = 1000;
	/** Limite de nós visitados na procura de órfãos (um diretório gigante não trava a execução). */
	public const MAX_NODES = 20000;

	public function __construct(
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly TeamMapper $teams,
		private readonly StructureBuilder $builder,
		private readonly ProjectService $projectService,
		private readonly FileCopier $copier,
		private readonly IntegrityStore $store,
		private readonly AuditService $audit,
		private readonly NotificationSender $sender,
		private readonly Recipients $recipients,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Este arquivo entra na amostra de hoje? Determinístico por arquivo e dia (a mesma execução repetida no mesmo
	 * dia lê os mesmos arquivos; amanhã, outros).
	 */
	public static function sampled(int $fileId, int $now, int $percent = self::SAMPLE_PERCENT): bool {
		return crc32($fileId . ':' . gmdate('Y-m-d', $now)) % 100 < $percent;
	}

	/**
	 * Verifica a obra e guarda o resultado; audita e avisa quando o estado de integridade muda.
	 *
	 * @param string $actor quem pediu (`occ` ou nulo para o job)
	 * @return array<string, mixed> o resultado guardado
	 */
	public function run(Project $project, bool $full, ?string $actor, int $grace = self::GRACE): array {
		$previous = $this->store->get($project->getId());
		$now = $this->time->getTime();
		$result = $this->verify($project, $full, $previous['at'] ?? 0, $now, $grace);
		$this->store->save($project->getId(), $result);
		$wasOk = $previous === null || $previous['ok'];
		if (!$result['ok'] && ($wasOk || $previous['signature'] !== $result['signature'])) {
			$codes = [];
			foreach ($result['problems'] as $p) {
				$codes[$p['code']] = ($codes[$p['code']] ?? 0) + 1;
			}
			$this->audit->log($project->getId(), $actor, 'integrity.failed', 'project', (string)$project->getId(), ['problems' => $result['problemCount'], 'codes' => $codes]);
			$this->notifyAdmins($project, $result['problemCount']);
		} elseif ($result['ok'] && !$wasOk) {
			$this->audit->log($project->getId(), $actor, 'integrity.recovered', 'project', (string)$project->getId(), []);
		}
		return $result;
	}

	/**
	 * Só verifica (sem guardar nem avisar).
	 *
	 * @param int $since instante da execução anterior: arquivos com `mtime` maior têm o SHA relido
	 * @param bool $hash false: não lê conteúdo nenhum (só existência e tamanho do cache), para checagens rápidas
	 * @return array{at: int, full: bool, ok: bool, files: int, hashed: int, deferred: int, problemCount: int, problems: list<array<string, mixed>>, containers: list<int>, signature: string}
	 */
	public function verify(Project $project, bool $full, int $since, int $now, int $grace = self::GRACE, bool $hash = true): array {
		$problems = [];
		$count = 0;
		$affected = [];
		$note = static function (string $code, array $extra) use (&$problems, &$count, &$affected): void {
			$count++;
			if (isset($extra['containerRow'])) {
				$affected[(int)$extra['containerRow']] = true;
			}
			if (count($problems) < self::MAX_PROBLEMS) {
				unset($extra['containerRow']);
				$problems[] = ['code' => $code] + $extra;
			}
		};
		$files = 0;
		$hashed = 0;
		$deferred = 0;

		try {
			$root = $this->builder->projectRoot($project);
		} catch (ProjectException) {
			$note(self::FOLDER_MISSING, []);
			return $this->result($now, $full, $files, $hashed, $deferred, $count, $problems, $affected);
		}
		$template = $this->projectService->templateOf($project);
		$teams = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$teams[$t->getId()] = $t;
		}
		$containers = $this->containers->findByProject($project->getId());
		$known = [];
		$idsByTeam = [];
		foreach ($containers as $c) {
			$idsByTeam[$c->getTeamId()][$c->getContainerId()] = true;
			$history = $this->revisions->findByContainer($c->getId());
			$specs = [
				['shared', $c->getFileidShared(), $c->getSharedRev(), 'approved', ContainerState::Shared->value],
				['published', $c->getFileidPublished(), $c->getPublishedRev(), 'accepted', ContainerState::Published->value],
			];
			foreach ($specs as [$kind, $fileid, $rev, $decision, $state]) {
				if ($fileid === null || $rev < 1) {
					continue;
				}
				$known[$fileid] = true;
				$files++;
				$this->checkFile($root, $c, $kind, $fileid, $this->recorded($history, $decision, $state, $rev), $full, $since, $now, $grace, $hash, $hashed, $deferred, $note);
			}
		}
		$this->scanOrphans($root, $template, $teams, $known, $idsByTeam, $now, $grace, $note);
		return $this->result($now, $full, $files, $hashed, $deferred, $count, $problems, $affected);
	}

	/**
	 * @param callable(string, array<string, mixed>): void $note
	 */
	private function checkFile(Folder $root, Container $c, string $kind, int $fileid, ?ContainerRevision $recorded, bool $full, int $since, int $now, int $grace, bool $hash, int &$hashed, int &$deferred, callable $note): void {
		$base = ['container' => $c->getContainerId(), 'containerRow' => $c->getId(), 'kind' => $kind, 'fileid' => $fileid];
		$node = $root->getFirstNodeById($fileid);
		if (!$node instanceof File) {
			$note(self::MISSING, $base);
			return;
		}
		$base['path'] = $this->relative($root, $node);
		if ($recorded === null || $recorded->getSha256() === null) {
			$note(self::NO_RECORD, $base);
			return;
		}
		$mtime = $node->getMTime();
		if ($grace > 0 && $mtime > $now - $grace) {
			$deferred++;
			return;
		}
		$deep = $hash && ($full || $mtime > $since || self::sampled($fileid, $now));
		if (!$deep) {
			// o tamanho vem do armazenamento (stat), não do cache de arquivos: o cache pode estar defasado
			if ($recorded->getSize() !== null && $this->storedSize($node) !== $recorded->getSize()) {
				$note(self::SIZE, $base);
			}
			return;
		}
		try {
			$h = $this->copier->hash($node);
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: não foi possível ler o arquivo ' . $fileid . ' na verificação de integridade', ['app' => 'bimcde', 'exception' => $e]);
			$note(self::MISSING, $base);
			return;
		}
		$hashed++;
		if ($recorded->getSize() !== null && $h['size'] !== $recorded->getSize()) {
			$note(self::SIZE, $base);
		} elseif (!hash_equals((string)$recorded->getSha256(), $h['sha256'])) {
			$note(self::HASH, $base);
		}
	}

	/**
	 * @param array<int, Team> $teams
	 * @param array<int, true> $known file ids referenciados por algum contêiner
	 * @param array<int, array<string, true>> $idsByTeam contêineres da obra por equipe
	 * @param callable(string, array<string, mixed>): void $note
	 */
	private function scanOrphans(Folder $root, ProjectTemplate $template, array $teams, array $known, array $idsByTeam, int $now, int $grace, callable $note): void {
		$budget = self::MAX_NODES;
		foreach ($teams as $team) {
			foreach (['shared', 'published'] as $area) {
				$dir = $this->folderAt($root, $template->root . '/' . $template->areas[$area] . '/' . $team->getCode());
				if ($dir !== null) {
					$this->walk($dir, $budget, function (File $f) use ($root, $known, $now, $grace, $note): void {
						if (!isset($known[$f->getId()]) && ($grace <= 0 || $f->getMTime() <= $now - $grace)) {
							$note(self::ORPHAN, ['path' => $this->relative($root, $f), 'fileid' => $f->getId()]);
						}
					});
				}
			}
			$archive = $this->folderAt($root, $template->root . '/' . $template->areas['archived'] . '/' . $team->getCode());
			if ($archive === null) {
				continue;
			}
			foreach ($archive->getDirectoryListing() as $child) {
				if ($child instanceof Folder && !isset($idsByTeam[$team->getId()][$child->getName()]) && ($grace <= 0 || $child->getMTime() <= $now - $grace)) {
					$note(self::ORPHAN, ['path' => $this->relative($root, $child), 'fileid' => $child->getId()]);
				}
			}
		}
	}

	/** @param callable(File): void $onFile */
	private function walk(Folder $dir, int &$budget, callable $onFile): void {
		foreach ($dir->getDirectoryListing() as $node) {
			if ($budget-- <= 0) {
				return;
			}
			if (str_starts_with($node->getName(), '.')) {
				continue;
			}
			if ($node instanceof Folder) {
				$this->walk($node, $budget, $onFile);
			} elseif ($node instanceof File) {
				$onFile($node);
			}
		}
	}

	/** Tamanho real do arquivo no armazenamento (cai no do cache se o armazenamento não o informa). */
	private function storedSize(File $node): int {
		try {
			$size = $node->getStorage()->filesize($node->getInternalPath());
		} catch (Throwable) {
			$size = false;
		}
		return is_int($size) || is_float($size) ? (int)$size : (int)$node->getSize();
	}

	private function folderAt(Folder $root, string $path): ?Folder {
		$node = $root->nodeExists($path) ? $root->get($path) : null;
		return $node instanceof Folder ? $node : null;
	}

	private function relative(Folder $root, Node $node): string {
		return ltrim($root->getRelativePath($node->getPath()) ?? '', '/');
	}

	/** @param list<ContainerRevision> $history */
	private function recorded(array $history, string $decision, string $state, int $rev): ?ContainerRevision {
		$found = null;
		foreach ($history as $r) {
			if ($r->getDecision() === $decision && $r->getState() === $state && $r->getRevNumber() === $rev) {
				$found = $r;
			}
		}
		return $found;
	}

	/**
	 * @param list<array<string, mixed>> $problems
	 * @param array<int, true> $affected
	 * @return array{at: int, full: bool, ok: bool, files: int, hashed: int, deferred: int, problemCount: int, problems: list<array<string, mixed>>, containers: list<int>, signature: string}
	 */
	private function result(int $now, bool $full, int $files, int $hashed, int $deferred, int $count, array $problems, array $affected): array {
		$keys = array_map(static fn (array $p): string => $p['code'] . ':' . ($p['fileid'] ?? '') . ':' . ($p['container'] ?? ''), $problems);
		sort($keys);
		return [
			'at' => $now,
			'full' => $full,
			'ok' => $count === 0,
			'files' => $files,
			'hashed' => $hashed,
			'deferred' => $deferred,
			'problemCount' => $count,
			'problems' => $problems,
			'containers' => array_slice(array_keys($affected), 0, self::MAX_CONTAINERS),
			'signature' => $count === 0 ? '' : sha1(implode('|', $keys) . '#' . $count),
		];
	}

	private function notifyAdmins(Project $project, int $count): void {
		try {
			foreach ($this->recipients->withRoles($project->getId(), [Role::Admin]) as $uid) {
				$this->sender->send($uid, 'integrity_warning', ['project_id' => $project->getId(), 'project' => $project->getCode(), 'count' => $count], 'integrity', (string)$project->getId());
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: não foi possível avisar os administradores da obra ' . $project->getCode() . ' sobre a integridade', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
