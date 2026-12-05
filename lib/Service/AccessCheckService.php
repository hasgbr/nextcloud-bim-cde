<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\PathTraversalException;
use OCA\BimCde\Exception\ProjectException;
use OCP\Files\IRootFolder;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Explica o acesso de um usuário a um caminho de uma obra (`occ bimcde:access:check`; base do
 * simulador da 1.5/1.7).
 *
 * Não confia no cálculo do app: a permissão efetiva vem do próprio Nextcloud, resolvendo o nó na
 * home do usuário (`getUserFolder($uid)->getFirstNodeById`). O resto (papéis, grupos, shares que
 * cobrem o caminho e regra da camada 2) explica de onde ela vem.
 */
class AccessCheckService {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly ProjectAccessService $access,
		private readonly TeamMapper $teams,
		private readonly ProjectShareMapper $projectShares,
		private readonly AclRuleMapper $aclRules,
		private readonly StructureBuilder $builder,
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $users,
		private readonly IGroupManager $groups,
		private readonly IL10N $l,
	) {
	}

	/**
	 * @param string $path relativo à pasta da obra (ex.: `Obra/01_COMPARTILHADO/ELE`); '' = a pasta da obra
	 * @return array{
	 *     path: string,
	 *     exists: bool,
	 *     is_dir: bool,
	 *     memberships: list<string>,
	 *     groups: list<string>,
	 *     shares: list<array{kind: string, team: ?string, group: string, source: string, permissions: int, member: bool}>,
	 *     effective: ?int,
	 *     user_path: ?string,
	 *     layer2: int,
	 *     layer2_active: bool,
	 *     structural: bool,
	 * }
	 * @throws ProjectException NOT_FOUND (usuário) ou INVALID (caminho)
	 */
	public function explain(string $uid, Project $project, string $path): array {
		$user = $this->users->get($uid);
		if ($user === null) {
			throw new ProjectException($this->l->t('User not found.'), ProjectException::NOT_FOUND);
		}
		try {
			$path = PathRuleResolver::normalize($path);
		} catch (PathTraversalException $e) {
			throw new ProjectException($this->l->t('Invalid path.'), ProjectException::INVALID, $e);
		}
		$pid = $project->getId();
		$template = $this->projects->templateOf($project);
		$teams = [];
		foreach ($this->teams->findByProject($pid) as $t) {
			$teams[$t->getId()] = $t;
		}

		$this->access->clearCache();
		$memberships = [];
		foreach ($this->access->memberships($uid, $pid) as $m) {
			$team = $m->getTeamId() !== null ? ($teams[$m->getTeamId()] ?? null) : null;
			$via = $m->getPrincipalType() === Member::PRINCIPAL_GROUP ? ' (' . $this->l->t('via group %s', [$m->getPrincipalId()]) . ')' : '';
			$memberships[] = $m->getRole() . ($team !== null ? '@' . $team->getCode() : '') . $via;
		}

		$userGroups = array_map('strval', $this->groups->getUserGroupIds($user));
		$managed = array_values(array_filter($userGroups, static fn (string $g) => ManagedGroups::projectIdOf($g) === $pid));

		$shares = [];
		foreach ($this->projectShares->findByProject($pid) as $row) {
			$team = $row->getTeamId() !== null ? ($teams[$row->getTeamId()] ?? null) : null;
			try {
				$source = $this->builder->relativePathFor($template, $row->getKind(), $team);
			} catch (\InvalidArgumentException) {
				continue;
			}
			if ($path === $source || str_starts_with($path, $source . '/')) {
				$gid = $row->getGroupId() ?? '';
				$shares[] = [
					'kind' => $row->getKind(),
					'team' => $team?->getCode(),
					'group' => $gid,
					'source' => $source,
					'permissions' => $row->getPermissions(),
					'member' => in_array($gid, $managed, true),
				];
			}
		}

		$exists = false;
		$isDir = false;
		$effective = null;
		$userPath = null;
		try {
			$root = $this->builder->projectRoot($project);
			$node = $path === '' ? $root : ($root->nodeExists($path) ? $root->get($path) : null);
		} catch (ProjectException) {
			$node = null;
		}
		if ($node !== null) {
			$exists = true;
			$isDir = $node->getType() === \OCP\Files\FileInfo::TYPE_FOLDER;
			$seen = $this->rootFolder->getUserFolder($uid)->getFirstNodeById($node->getId());
			if ($seen !== null) {
				$effective = $seen->getPermissions();
				$userPath = $this->rootFolder->getUserFolder($uid)->getRelativePath($seen->getPath());
			}
		}

		$resolver = new PathRuleResolver(
			PathRuleResolver::fromAclRules($this->aclRules->findByProject($pid)),
			$template->structuralPaths(array_values(array_map(static fn (Team $t) => $t->getCode(), $teams))),
		);
		return [
			'path' => $path,
			'exists' => $exists,
			'is_dir' => $isDir,
			'memberships' => $memberships,
			'groups' => $managed,
			'shares' => $shares,
			'effective' => $effective,
			'user_path' => $userPath,
			'layer2' => $resolver->resolve($path, PathRuleResolver::subjectsFor($this->access->memberships($uid, $pid))),
			// a máscara (camada 2) só entra na 1.6, e só para obras legadas ou com regras finas
			'layer2_active' => false,
			'structural' => $resolver->isStructural($path),
		];
	}
}
