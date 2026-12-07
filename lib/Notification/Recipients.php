<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\Bcf\BcfPolicy;
use OCA\BimCde\Service\ProjectAccessService;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Quem recebe o quê: resolve papéis e equipes de uma obra em uids (expandindo participações por grupo)
 * e confere se alguém ainda pode ver os apontamentos da obra (quem saiu da obra não recebe títulos).
 */
class Recipients {
	/** Teto de pessoas lidas de um grupo-principal, para um grupo enorme não travar o disparo. */
	private const GROUP_LIMIT = 500;

	public function __construct(
		private readonly MemberMapper $members,
		private readonly IGroupManager $groups,
		private readonly IUserManager $users,
		private readonly ProjectAccessService $access,
	) {
	}

	/**
	 * Contas ativas com algum dos papéis na obra (opcionalmente só de uma equipe).
	 *
	 * @param list<Role> $roles
	 * @return list<string> uids, sem repetição
	 */
	public function withRoles(int $projectId, array $roles, ?int $teamId = null): array {
		$wanted = array_map(static fn (Role $r) => $r->value, $roles);
		$found = [];
		foreach ($this->members->findActiveByProject($projectId) as $m) {
			if (!in_array($m->getRole(), $wanted, true) || ($teamId !== null && $m->getTeamId() !== $teamId)) {
				continue;
			}
			foreach ($this->expand($m) as $uid) {
				$found[$uid] = true;
			}
		}
		return array_values(array_filter(array_map('strval', array_keys($found)), $this->enabled(...)));
	}

	/** Participa da obra com papel que vê apontamentos (leitor não vê). */
	public function canSeeIssues(string $uid, int $projectId): bool {
		return (new BcfPolicy($uid, $this->access->getRoles($uid, $projectId)))->canView();
	}

	/**
	 * Quem lê ainda pode ver este aviso? O título do apontamento fica gravado no sino e no Activity; ao
	 * mostrá-lo de novo, quem já não participa da obra com papel que vê apontamentos não o recebe.
	 *
	 * @param array<string, mixed> $params
	 */
	public function mayRead(string $uid, string $subject, array $params): bool {
		if (!MessageBuilder::isIssueSubject($subject)) {
			return true;
		}
		return $this->canSeeIssues($uid, (int)($params['project_id'] ?? 0));
	}

	/** Ainda é administrador da obra (avisos de integridade só vão a quem administra). */
	public function isAdmin(string $uid, int $projectId): bool {
		return in_array(Role::Admin, $this->access->getRoles($uid, $projectId), true);
	}

	/** A conta existe e está habilitada. */
	public function enabled(string $uid): bool {
		$user = $this->users->get($uid);
		return $user !== null && $user->isEnabled();
	}

	/** @return list<string> */
	private function expand(Member $m): array {
		if ($m->getPrincipalType() === Member::PRINCIPAL_USER) {
			return [$m->getPrincipalId()];
		}
		$group = $this->groups->get($m->getPrincipalId());
		if ($group === null) {
			return [];
		}
		return array_values(array_map(static fn ($u) => $u->getUID(), $group->searchUsers('', self::GROUP_LIMIT)));
	}
}
