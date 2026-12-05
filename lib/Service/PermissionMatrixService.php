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
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Storage\ProjectMountResolver;

/**
 * Matriz de permissões de uma obra para a tela "Permissões" (etapa 1.7).
 *
 * Obra ISO: papel × área, calculada a partir dos compartilhamentos **gravados** da obra
 * (`bimcde_shares`) e dos grupos a que cada papel dá direito (ManagedGroups). Uma área recebe o
 * OR das permissões de todos os shares cuja origem é a área ou uma pasta acima dela. É a mesma
 * regra que o Nextcloud aplica, então a matriz mostra o modelo, não uma tabela escrita à parte.
 *
 * Obra legada: a máscara (ligada ou não) e as regras (`bimcde_acl_rules`).
 */
class PermissionMatrixService {
	/** Colunas da matriz ISO, na ordem exibida. `wip_own`/`wip_other` = WIP da própria equipe / das outras. */
	public const COLUMNS = ['mgmt', 'shared', 'published', 'archived', 'reference', 'wip_own', 'wip_other'];

	public function __construct(
		private readonly ProjectService $projects,
		private readonly ProjectShareMapper $shares,
		private readonly TeamMapper $teams,
		private readonly StructureBuilder $builder,
		private readonly AclService $acl,
	) {
	}

	/**
	 * @return array{
	 *     mode: string,
	 *     mask: bool,
	 *     columns: list<array{key: string, path: string}>,
	 *     rows: list<array{role: string, cells: list<?int>}>,
	 *     rules: list<array{subject: string, path: string, permissions: string}>,
	 *     structural: list<string>,
	 * }
	 */
	public function matrix(Project $project): array {
		if ($project->getMode() === Project::MODE_LEGACY) {
			return [
				'mode' => Project::MODE_LEGACY,
				'mask' => ProjectMountResolver::isMasked($project),
				'columns' => [],
				'rows' => [],
				'rules' => $this->rules($project),
				'structural' => $this->projects->structuralPaths($project),
			];
		}
		$template = $this->projects->templateOf($project);
		$pid = $project->getId();
		$teams = [];
		foreach ($this->teams->findByProject($pid) as $t) {
			$teams[$t->getId()] = $t;
		}
		// shares gravados: origem (relativa à pasta da obra), grupo, permissões
		$shares = [];
		foreach ($this->shares->findByProject($pid) as $s) {
			$team = $s->getTeamId() !== null ? ($teams[$s->getTeamId()] ?? null) : null;
			$shares[] = [
				'kind' => $s->getKind(),
				'source' => $this->builder->relativePathFor($template, $s->getKind(), $team),
				'group' => (string)$s->getGroupId(),
				'perms' => $s->getPermissions(),
			];
		}
		$areaPath = static fn (string $area): string => $template->root . '/' . $template->areas[$area];
		$columns = [];
		foreach (self::COLUMNS as $key) {
			$columns[] = ['key' => $key, 'path' => match ($key) {
				'wip_own', 'wip_other' => $template->wip . '/<…>',
				default => $areaPath($key),
			}];
		}
		$rows = [];
		foreach (Role::cases() as $role) {
			$groups = ManagedGroups::forRole($pid, $role);
			$cells = [];
			foreach (self::COLUMNS as $key) {
				if ($key === 'wip_own' || $key === 'wip_other') {
					// WIP: só pelo grupo da equipe; os outros grupos não alcançam a pasta WIP
					$perm = null;
					if ($key === 'wip_own' && $role->requiresTeam()) {
						foreach ($shares as $s) {
							if ($s['kind'] === ProjectShare::KIND_WIP) {
								$perm = ($perm ?? 0) | $s['perms'];
							}
						}
					}
					$cells[] = $perm;
					continue;
				}
				$cells[] = self::covering($shares, $groups, $areaPath($key));
			}
			$rows[] = ['role' => $role->value, 'cells' => $cells];
		}
		return [
			'mode' => Project::MODE_ISO,
			'mask' => false,
			'columns' => $columns,
			'rows' => $rows,
			'rules' => [],
			'structural' => [],
		];
	}

	/** @return list<array{subject: string, path: string, permissions: string}> */
	public function rules(Project $project): array {
		$out = [];
		foreach ($this->acl->rules($project) as $r) {
			$out[] = [
				'subject' => $this->acl->subjectLabel($r),
				'path' => $r->getPath(),
				'permissions' => AclService::permissionLetters($r->getPermissions()),
			];
		}
		usort($out, static fn (array $a, array $b) => [$a['path'], $a['subject']] <=> [$b['path'], $b['subject']]);
		return $out;
	}

	/**
	 * OR das permissões dos shares dos grupos dados cuja origem é `$path` ou uma pasta acima;
	 * null se nenhum share alcança o caminho.
	 *
	 * @param list<array{kind: string, source: string, group: string, perms: int}> $shares
	 * @param list<string> $groups
	 */
	public static function covering(array $shares, array $groups, string $path): ?int {
		$perm = null;
		foreach ($shares as $s) {
			if (!in_array($s['group'], $groups, true)) {
				continue;
			}
			if ($path === $s['source'] || str_starts_with($path, $s['source'] . '/')) {
				$perm = ($perm ?? 0) | $s['perms'];
			}
		}
		return $perm;
	}
}
