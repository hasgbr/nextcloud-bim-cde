<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Model\Role;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Quem participa de qual obra e com quais papéis.
 *
 * Fonte de verdade: as participações ativas em `bimcde_members`, diretas ou pelos grupos do
 * usuário (IGroupManager). Ser administrador do Nextcloud **não** dá papel em obra nenhuma.
 * Todo endpoint e comando chama `assertMember`/`assertRole` antes de qualquer outra coisa
 * (docs/PLANO.md §0.4-7).
 *
 * Mantém um cache por instância (uma requisição), indexado por usuário e obra.
 */
class ProjectAccessService {
	/** @var array<string, list<Member>> */
	private array $cache = [];

	public function __construct(
		private readonly MemberMapper $members,
		private readonly IGroupManager $groups,
		private readonly IUserManager $users,
	) {
	}

	/**
	 * Participações ativas do usuário na obra (diretas e por grupo).
	 *
	 * @return list<Member>
	 */
	public function memberships(string $uid, int $projectId): array {
		$key = $uid . "\0" . $projectId;
		return $this->cache[$key] ??= $this->members->findActiveForUser($uid, $this->groupIds($uid), $projectId);
	}

	/**
	 * Papéis distintos do usuário na obra, na ordem da enum Role. Papéis desconhecidos no banco
	 * são ignorados (nunca concedem nada).
	 *
	 * @return list<Role>
	 */
	public function getRoles(string $uid, int $projectId): array {
		$found = [];
		foreach ($this->memberships($uid, $projectId) as $m) {
			$role = Role::tryFrom($m->getRole());
			if ($role !== null) {
				$found[$role->value] = true;
			}
		}
		return array_values(array_filter(Role::cases(), static fn (Role $r) => isset($found[$r->value])));
	}

	public function isMember(string $uid, int $projectId): bool {
		return $this->getRoles($uid, $projectId) !== [];
	}

	/** @throws AccessDeniedException se o usuário não participa da obra */
	public function assertMember(string $uid, int $projectId): void {
		if (!$this->isMember($uid, $projectId)) {
			throw new AccessDeniedException('Not a member of this project');
		}
	}

	/**
	 * Exige pelo menos um dos papéis.
	 *
	 * @throws AccessDeniedException se o usuário não tem nenhum deles na obra
	 */
	public function assertRole(string $uid, int $projectId, Role ...$allowed): void {
		if (array_intersect(
			array_map(static fn (Role $r) => $r->value, $this->getRoles($uid, $projectId)),
			array_map(static fn (Role $r) => $r->value, $allowed),
		) === []) {
			throw new AccessDeniedException('Insufficient role in this project');
		}
	}

	/**
	 * Equipes (ids) em que o usuário tem papel de equipe (team_lead/team_member), opcionalmente só
	 * com um papel específico.
	 *
	 * @return list<int>
	 */
	public function teamsOf(string $uid, int $projectId, ?Role $role = null): array {
		$teams = [];
		foreach ($this->memberships($uid, $projectId) as $m) {
			$r = Role::tryFrom($m->getRole());
			$team = $m->getTeamId();
			if ($r !== null && $r->requiresTeam() && $team !== null && ($role === null || $role === $r)) {
				$teams[$team] = true;
			}
		}
		return array_keys($teams);
	}

	/**
	 * Sujeitos do usuário para o PathRuleResolver (papéis, equipes, papel@equipe).
	 *
	 * @return list<string>
	 */
	public function subjectsOf(string $uid, int $projectId): array {
		return PathRuleResolver::subjectsFor($this->memberships($uid, $projectId));
	}

	/**
	 * Ids das obras em que o usuário tem participação ativa.
	 *
	 * @return list<int>
	 */
	public function projectIdsOf(string $uid): array {
		$ids = [];
		foreach ($this->members->findActiveForUser($uid, $this->groupIds($uid)) as $m) {
			if (Role::tryFrom($m->getRole()) !== null) {
				$ids[$m->getProjectId()] = true;
			}
		}
		return array_keys($ids);
	}

	/** Esquece o cache (depois de alterar participações na mesma requisição). */
	public function clearCache(): void {
		$this->cache = [];
	}

	/** @return list<string> */
	private function groupIds(string $uid): array {
		$user = $this->users->get($uid);
		// strval: grupos com id numérico podem chegar como int do array
		return $user === null ? [] : array_map('strval', $this->groups->getUserGroupIds($user));
	}
}
