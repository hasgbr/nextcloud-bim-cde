<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Event\MemberAdded;
use OCA\BimCde\Event\MemberEnded;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;

/**
 * Participações em obras: adicionar e encerrar (o registro nunca é apagado; ISO 19650-5).
 *
 * Depois de cada mudança, os grupos gerenciados são recalculados (GroupSyncService), o que
 * concede ou retira o acesso aos shares nativos. Não verifica autorização (ver ProjectService).
 */
class MemberService {
	public function __construct(
		private readonly MemberMapper $members,
		private readonly TeamMapper $teams,
		private readonly ProjectService $projects,
		private readonly GroupSyncService $groupSync,
		private readonly ProjectAccessService $access,
		private readonly ServiceAccount $serviceAccount,
		private readonly AuditService $audit,
		private readonly EventBus $bus,
		private readonly ProjectMapper $projectRows,
		private readonly IUserManager $users,
		private readonly IGroupManager $groups,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Adiciona uma participação.
	 *
	 * @param string $principalType Member::PRINCIPAL_USER ou PRINCIPAL_GROUP
	 * @param ?int $teamId obrigatório para team_lead/team_member; proibido nos demais papéis
	 * @throws ProjectException INVALID, NOT_FOUND ou CONFLICT
	 */
	public function add(int $projectId, string $principalType, string $principalId, Role $role, ?int $teamId, string $actor): Member {
		$project = $this->projects->getActiveProject($projectId);
		$this->validatePrincipal($principalType, $principalId);
		if ($role->requiresTeam() && $teamId === null) {
			throw new ProjectException($this->l->t('This role requires a team.'), ProjectException::INVALID);
		}
		if (!$role->requiresTeam() && $teamId !== null) {
			throw new ProjectException($this->l->t('This role cannot be linked to a team.'), ProjectException::INVALID);
		}
		if ($teamId !== null) {
			try {
				$team = $this->teams->find($teamId);
			} catch (DoesNotExistException $e) {
				throw new ProjectException($this->l->t('Team not found.'), ProjectException::NOT_FOUND, $e);
			}
			if ($team->getProjectId() !== $project->getId()) {
				throw new ProjectException($this->l->t('Team not found.'), ProjectException::NOT_FOUND);
			}
		}
		foreach ($this->members->findActiveByProject($projectId) as $m) {
			if ($m->getPrincipalType() === $principalType && $m->getPrincipalId() === $principalId
				&& $m->getRole() === $role->value && $m->getTeamId() === $teamId) {
				throw new ProjectException($this->l->t('This participation already exists.'), ProjectException::CONFLICT);
			}
		}

		$m = new Member();
		$m->setProjectId($projectId);
		$m->setPrincipalType($principalType);
		$m->setPrincipalId($principalId);
		$m->setRole($role->value);
		$m->setTeamId($teamId);
		$m->setAddedAt($this->time->getTime());
		$m->setAddedBy($actor);
		$m = $this->members->insert($m);

		$changes = $this->groupSync->sync($projectId);
		$this->access->clearCache();
		$this->audit->log($projectId, $actor, 'member.added', 'member', (string)$m->getId(), [
			'principal_type' => $principalType,
			'principal_id' => $principalId,
			'role' => $role->value,
			'team_id' => $teamId,
			'groups' => $changes,
		]);
		$this->bus->publish(new MemberAdded($projectId, $project->getCode(), $actor, $m->getId(), $principalType, $principalId, $role->value, $teamId));
		return $m;
	}

	/**
	 * Encerra uma participação (grava quem, quando e o motivo) e retira os acessos que só ela dava.
	 *
	 * Pedidos de pessoas (interface, API e `occ`) exigem motivo e não podem encerrar a última
	 * participação de administrador da obra que ainda tem uma conta ativa: sem ela ninguém mais
	 * administraria a obra pela interface (o administrador do Nextcloud não é admin das obras).
	 * Encerramentos automáticos (`$system`, conta ou grupo excluídos no Nextcloud) não são barrados,
	 * porque a conta já não existe; a obra fica sem administrador até alguém ser adicionado por `occ`.
	 *
	 * @param ?string $reason motivo (obrigatório, salvo em `$system`)
	 * @param bool $system encerramento automático do próprio app, sem as duas travas acima
	 * @throws ProjectException NOT_FOUND, CONFLICT (já encerrada ou último administrador) ou
	 *                          INVALID (sem motivo)
	 */
	public function end(int $memberId, string $actor, ?string $reason = null, bool $system = false): Member {
		try {
			$m = $this->members->find($memberId);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Participation not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($m->getEndedAt() !== null) {
			throw new ProjectException($this->l->t('This participation has already ended.'), ProjectException::CONFLICT);
		}
		if (!$system) {
			if ($reason === null || trim($reason) === '') {
				throw new ProjectException($this->l->t('Enter the reason for ending the participation.'), ProjectException::INVALID);
			}
			$this->assertNotLastAdmin($m);
		}
		$m->setEndedAt($this->time->getTime());
		$m->setEndedBy($actor);
		$m->setEndReason($reason === null || trim($reason) === '' ? null : trim($reason));
		$m = $this->members->update($m);

		$changes = $this->groupSync->sync($m->getProjectId());
		$this->access->clearCache();
		$this->audit->log($m->getProjectId(), $actor, 'member.ended', 'member', (string)$m->getId(), [
			'reason' => $m->getEndReason(),
			'groups' => $changes,
		]);
		try {
			$code = $this->projectRows->find($m->getProjectId())->getCode();
		} catch (DoesNotExistException) {
			$code = '';
		}
		$this->bus->publish(new MemberEnded($m->getProjectId(), $code, $actor, $m->getId(), $m->getPrincipalType(), $m->getPrincipalId(), $m->getRole(), $m->getTeamId(), $m->getEndReason()));
		return $m;
	}

	/**
	 * Recusa encerrar a última participação `admin` ativa que ainda dá acesso a alguém.
	 *
	 * Conta como administrador restante outra participação `admin` ativa cuja conta existe e está
	 * habilitada, ou cujo grupo tem ao menos uma conta habilitada (a conta de serviço não conta).
	 *
	 * @throws ProjectException CONFLICT
	 */
	private function assertNotLastAdmin(Member $ending): void {
		if ($ending->getRole() !== Role::Admin->value) {
			return;
		}
		foreach ($this->members->findActiveByProject($ending->getProjectId()) as $other) {
			if ($other->getId() !== $ending->getId() && $other->getRole() === Role::Admin->value
				&& $this->givesAccessToSomeone($other)) {
				return;
			}
		}
		throw new ProjectException($this->l->t('This is the last administrator of the project. Add another administrator before ending this participation.'), ProjectException::CONFLICT);
	}

	/** A participação vale para ao menos uma conta habilitada (que não seja a conta de serviço)? */
	private function givesAccessToSomeone(Member $m): bool {
		$service = $this->serviceAccount->uid();
		if ($m->getPrincipalType() === Member::PRINCIPAL_USER) {
			$user = $this->users->get($m->getPrincipalId());
			return $user !== null && $user->isEnabled() && $user->getUID() !== $service;
		}
		$group = $this->groups->get($m->getPrincipalId());
		if ($group === null) {
			return false;
		}
		foreach ($group->getUsers() as $user) {
			if ($user->isEnabled() && $user->getUID() !== $service) {
				return true;
			}
		}
		return false;
	}

	private function validatePrincipal(string $type, string $id): void {
		if ($type === Member::PRINCIPAL_USER) {
			if (!$this->users->userExists($id)) {
				throw new ProjectException($this->l->t('User not found.'), ProjectException::NOT_FOUND);
			}
			if ($id === $this->serviceAccount->uid()) {
				throw new ProjectException($this->l->t('The service account cannot be a project member.'), ProjectException::INVALID);
			}
			return;
		}
		if ($type === Member::PRINCIPAL_GROUP) {
			if (ManagedGroups::projectIdOf($id) !== null) {
				throw new ProjectException($this->l->t('Groups managed by the CDE app cannot be added as members.'), ProjectException::INVALID);
			}
			if (!$this->groups->groupExists($id)) {
				throw new ProjectException($this->l->t('Group not found.'), ProjectException::NOT_FOUND);
			}
			return;
		}
		throw new ProjectException($this->l->t('Invalid member type.'), ProjectException::INVALID);
	}
}
