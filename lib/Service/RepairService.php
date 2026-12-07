<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectShare;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Model\ProjectTemplate;
use OCP\Files\Folder;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;
use Throwable;

/**
 * Reconcilia a estrutura de uma obra ISO com o banco do app (`occ bimcde:repair`, R-09).
 *
 * Verifica, nesta ordem (cada passo depende do anterior):
 * 1. pastas estruturais na conta de serviço (as que faltam são recriadas vazias; se a pasta da
 *    obra inteira sumiu, nada é recriado: isso é perda de dados e exige restauração);
 * 2. grupos gerenciados (os ausentes são recriados, com o nome exibido do template);
 * 3. shares nativos (ausente → recriado; permissões divergentes → corrigidas; linha do banco
 *    apontando para outro share → atualizada; share apontando para outra pasta → só avisa);
 * 4. composição dos grupos (GroupSyncService: a participação no banco é a fonte da verdade);
 * 5. montagens fora do lugar na home dos membros: só avisa, salvo com `$fixMounts` (o plano
 *    manda não forçar: o membro pode ter movido a pasta de propósito).
 *
 * Nunca apaga arquivos nem pastas. Com `$dryRun`, nada é alterado e o relatório diz o que seria
 * feito. Obras legadas (mode=legacy) não têm estrutura gerenciada e são ignoradas.
 */
class RepairService {
	public const FIXED = 'fixed';
	public const WOULD_FIX = 'would-fix';
	public const WARNING = 'warning';
	public const ERROR = 'error';

	public function __construct(
		private readonly ProjectService $projects,
		private readonly TeamMapper $teams,
		private readonly ProjectShareMapper $projectShares,
		private readonly StructureBuilder $builder,
		private readonly GroupSyncService $groupSync,
		private readonly ProjectAccessService $access,
		private readonly IGroupManager $groups,
		private readonly IShareManager $shares,
		private readonly AuditService $audit,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Verifica (e, sem `$dryRun`, corrige) uma obra.
	 *
	 * @param string $actor quem pediu (auditoria, só quando algo foi corrigido)
	 * @return list<array{check: string, status: string, detail: string}> só as divergências; vazio = obra íntegra
	 */
	public function repair(Project $project, bool $dryRun, bool $fixMounts, string $actor): array {
		$out = [];
		$add = static function (string $check, string $status, string $detail) use (&$out): void {
			$out[] = ['check' => $check, 'status' => $status, 'detail' => $detail];
		};
		$fixStatus = $dryRun ? self::WOULD_FIX : self::FIXED;

		if ($project->getMode() !== Project::MODE_ISO) {
			return [];
		}
		$pid = $project->getId();
		$template = $this->projects->templateOf($project);
		$teams = $this->teams->findByProject($pid);

		// 1. pastas
		try {
			$root = $this->builder->projectRoot($project);
		} catch (ProjectException $e) {
			$add('folders', self::ERROR, $e->getMessage() . ' ' . $this->l->t('Nothing was recreated: restore the folder from the trash bin or from a backup.'));
			return $out;
		}
		$folders = [];
		foreach ($template->structuralPaths(array_map(static fn (Team $t) => $t->getCode(), $teams)) as $path) {
			$folder = $this->walk($root, $path, $dryRun, $missing);
			if ($missing) {
				$add('folders', $fixStatus, $this->l->t('Missing folder: %s', [$path]));
			}
			if ($folder === false) {
				$add('folders', self::ERROR, $this->l->t('"%s" exists but is not a folder.', [$path]));
			} elseif ($folder !== null) {
				$folders[$path] = $folder;
			}
		}

		// 2. grupos
		$groups = [];
		foreach ($this->expectedGroups($project, $template, $teams) as $gid => $label) {
			$group = $this->groups->get($gid);
			if ($group === null) {
				$add('groups', $fixStatus, $this->l->t('Missing group: %s', [$gid]));
				if (!$dryRun) {
					$group = $this->builder->group($gid, $label);
				}
			}
			if ($group !== null) {
				$groups[$gid] = $group;
			}
		}

		// 3. shares
		$rows = $this->projectShares->findByProject($pid);
		foreach ($this->expectedShares($project, $template, $teams) as $spec) {
			[$kind, $team, $gid, $perms] = $spec;
			$label = $this->builder->mountLabel($template, $kind, $team);
			$name = $kind . ($team !== null ? ' ' . $team->getCode() : '');
			$folder = $folders[$this->builder->relativePathFor($template, $kind, $team)] ?? null;
			$group = $groups[$gid] ?? null;
			if ($folder === null || $group === null) {
				// só acontece no dry-run (fora dele, pasta e grupo já foram recriados acima) ou
				// quando há um arquivo no lugar da pasta (erro já relatado)
				if ($dryRun) {
					$add('shares', self::WOULD_FIX, $this->l->t('Missing share "%1$s" for group %2$s.', [$name, $gid]));
				}
				continue;
			}
			$row = null;
			foreach ($rows as $r) {
				if ($r->getKind() === $kind && $r->getTeamId() === $team?->getId()) {
					$row = $r;
				}
			}
			$native = $this->findNative($project, $row, $folder, $gid);
			$created = false;
			if ($native === null) {
				$add('shares', $fixStatus, $this->l->t('Missing share "%1$s" for group %2$s.', [$name, $gid]));
				if ($dryRun) {
					continue;
				}
				$native = $this->builder->nativeShare($project, $folder, $gid, $perms, $this->builder->target($project, $label));
				$this->groupSync->placeShareForGroup((int)$native->getId(), $gid);
				$created = true;
			} elseif ($native->getNodeId() !== $folder->getId()) {
				$add('shares', self::WARNING, $this->l->t('Share "%s" points to another folder. Check it manually.', [$name]));
				continue;
			} elseif ($native->getPermissions() !== $perms) {
				$add('shares', $fixStatus, $this->l->t('Share "%1$s" has permissions %2$s instead of %3$s.', [$name, Permission::toDav($native->getPermissions(), true), Permission::toDav($perms, true)]));
				if (!$dryRun) {
					$native->setPermissions($perms);
					$native = $this->shares->updateShare($native);
				}
			}
			$shareId = (int)$native->getId();
			if ($row === null || $row->getNcShareId() !== $shareId || $row->getPermissions() !== $perms || $row->getGroupId() !== $gid) {
				if (!$created) {
					$add('shares', $fixStatus, $this->l->t('The app record of share "%s" is out of date.', [$name]));
				}
				if (!$dryRun) {
					$this->saveRow($row, $project, $kind, $team, $shareId, $gid, $perms);
				}
			}
		}

		// 4. composição dos grupos (sem grupos ausentes no dry-run, o cálculo os trata como vazios)
		$changes = $this->groupSync->sync($pid, !$dryRun);
		foreach ($changes['added'] as $entry) {
			$add('members', $fixStatus, $this->l->t('Add to group: %s', [$entry]));
		}
		foreach ($changes['removed'] as $entry) {
			$add('members', $fixStatus, $this->l->t('Remove from group: %s', [$entry]));
		}
		foreach ($changes['missing'] as $entry) {
			$add('members', self::WARNING, $this->l->t('Group not found, members not checked: %s', [$entry]));
		}
		if (!$dryRun) {
			$this->access->clearCache();
		}

		// 5. montagens
		foreach ($this->groupSync->misplacedMounts($pid, $fixMounts && !$dryRun) as $entry) {
			$add('mounts', $fixMounts ? $fixStatus : self::WARNING, $this->l->t('Mount outside the standard place: %s', [$entry]));
		}

		$fixed = array_values(array_filter($out, static fn (array $f) => $f['status'] === self::FIXED));
		if ($fixed !== []) {
			$this->audit->log($pid, $actor, 'project.repaired', 'project', (string)$pid, [
				'fixed' => array_map(static fn (array $f) => $f['check'] . ': ' . $f['detail'], $fixed),
			]);
		}
		return $out;
	}

	/**
	 * Percorre (e cria, se faltar e não for dry-run) um caminho relativo à raiz da obra.
	 *
	 * @param-out bool $missing se algum trecho faltava
	 * @return Folder|null|false a pasta; null se falta e é dry-run; false se há um arquivo no caminho
	 */
	private function walk(Folder $root, string $path, bool $dryRun, ?bool &$missing): Folder|null|false {
		$missing = false;
		$node = $root;
		foreach (explode('/', $path) as $seg) {
			if ($node->nodeExists($seg)) {
				$next = $node->get($seg);
				if (!$next instanceof Folder) {
					return false;
				}
				$node = $next;
				continue;
			}
			$missing = true;
			if ($dryRun) {
				return null;
			}
			$node = $this->builder->folder($node, $seg);
		}
		return $node;
	}

	/**
	 * Grupos que a obra deve ter: gid → nome exibido.
	 *
	 * @param list<Team> $teams
	 * @return array<string, string>
	 */
	private function expectedGroups(Project $project, ProjectTemplate $template, array $teams): array {
		$pid = $project->getId();
		$code = $project->getCode();
		$g = [
			ManagedGroups::members($pid) => $code . ' – ' . $template->groups['members'],
			ManagedGroups::readers($pid) => $code . ' – ' . $template->groups['readers'],
			ManagedGroups::management($pid) => $code . ' – ' . $template->groups['mgmt'],
		];
		foreach ($teams as $t) {
			$g[ManagedGroups::team($pid, $t->getCode())] = $code . ' – ' . $template->teamGroupLabel($t->getCode());
		}
		return $g;
	}

	/**
	 * Shares que a obra deve ter (mesma tabela da criação, ProjectService::create).
	 *
	 * @param list<Team> $teams
	 * @return list<array{0: string, 1: ?Team, 2: string, 3: int}> tipo, equipe, grupo, permissões
	 */
	private function expectedShares(Project $project, ProjectTemplate $template, array $teams): array {
		$pid = $project->getId();
		$settings = $project->getSettings() ?? [];
		$rootPerms = Permission::READ | (($settings['allow_reshare'] ?? false) === true ? Permission::SHARE : 0);
		$s = [
			[ProjectShare::KIND_ROOT, null, ManagedGroups::members($pid), $rootPerms],
			[ProjectShare::KIND_PUBLISHED, null, ManagedGroups::readers($pid), Permission::READ],
			[ProjectShare::KIND_MGMT, null, ManagedGroups::management($pid), ProjectService::PERMS_WORK],
			[ProjectShare::KIND_REF, null, ManagedGroups::management($pid), ProjectService::PERMS_WORK],
		];
		foreach ($teams as $t) {
			$s[] = [ProjectShare::KIND_WIP, $t, ManagedGroups::team($pid, $t->getCode()), ProjectService::PERMS_WORK];
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			// obra encerrada: todos os compartilhamentos só leem, e o reparo não desfaz isso
			$s = array_map(static fn (array $e): array => [$e[0], $e[1], $e[2], Permission::READ], $s);
		}
		return $s;
	}

	/**
	 * Share nativo de grupo: o da linha do banco, se ainda existir e for do grupo; senão um share
	 * do dono para o grupo na pasta esperada (ex.: linha perdida numa restauração parcial).
	 */
	private function findNative(Project $project, ?ProjectShare $row, Folder $folder, string $gid): ?IShare {
		$id = $row?->getNcShareId();
		if ($id !== null) {
			try {
				$share = $this->shares->getShareById('ocinternal:' . $id);
				if ($share->getShareType() === IShare::TYPE_GROUP && $share->getSharedWith() === $gid) {
					return $share;
				}
			} catch (Throwable) {
				// apagado: procura pela pasta
			}
		}
		foreach ($this->shares->getSharesBy($project->getOwnerUid(), IShare::TYPE_GROUP, $folder, false, -1) as $share) {
			if ($share->getSharedWith() === $gid) {
				return $share;
			}
		}
		return null;
	}

	private function saveRow(?ProjectShare $row, Project $project, string $kind, ?Team $team, int $shareId, string $gid, int $perms): void {
		$isNew = $row === null;
		$row ??= new ProjectShare();
		$row->setProjectId($project->getId());
		$row->setKind($kind);
		$row->setTeamId($team?->getId());
		$row->setNcShareId($shareId);
		$row->setGroupId($gid);
		$row->setPermissions($perms);
		if ($isNew) {
			$this->projectShares->insert($row);
		} else {
			$this->projectShares->update($row);
		}
	}
}
