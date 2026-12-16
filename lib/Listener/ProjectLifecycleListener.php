<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\Compensation;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\RepairService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\GroupDeletedEvent;
use OCP\IUserSession;
use OCP\User\Events\UserDeletedEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Mantém as obras coerentes quando contas e grupos são excluídos fora do app (etapa 1.9):
 *
 * - **conta excluída** → as participações ativas dela são encerradas (motivo `user_deleted`),
 *   com auditoria; as linhas ficam como histórico (o `uid` fica gravado, ver R-19);
 * - **grupo gerenciado (`bimcde-*`) excluído** → auditoria `group.deleted_external` e `repair`
 *   da obra, que recria o grupo, os compartilhamentos e a composição a partir das participações.
 *   Não reage quando o próprio app desfaz uma operação (`Compensation::isRollingBack`) nem
 *   quando a obra já não existe.
 *
 * A exclusão da **conta de serviço** não passa por aqui: ela é impedida na etapa 1.10.
 * Falhas são registradas e nunca interrompem a operação original.
 *
 * @template-implements IEventListener<Event>
 */
class ProjectLifecycleListener implements IEventListener {
	public const REASON_USER_DELETED = 'user_deleted';
	public const REASON_GROUP_DELETED = 'group_deleted';

	public function __construct(
		private readonly MemberMapper $members,
		private readonly MemberService $memberService,
		private readonly ProjectMapper $projects,
		private readonly RepairService $repair,
		private readonly AuditService $audit,
		private readonly ServiceAccount $serviceAccount,
		private readonly IUserSession $session,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		try {
			if ($event instanceof UserDeletedEvent) {
				$this->userDeleted($event->getUser()->getUID());
			} elseif ($event instanceof GroupDeletedEvent) {
				$this->groupDeleted($event->getGroup()->getGID());
			}
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao tratar exclusão de conta ou grupo', ['app' => 'bimcde', 'exception' => $e]);
		}
	}

	private function userDeleted(string $uid): void {
		$actor = $this->session->getUser()?->getUID() ?? $this->serviceAccount->uid();
		foreach ($this->members->findActiveByPrincipal(Member::PRINCIPAL_USER, $uid) as $m) {
			try {
				$this->memberService->end($m->getId(), $actor, self::REASON_USER_DELETED, true);
			} catch (Throwable $e) {
				$this->logger->error('bimcde: não foi possível encerrar a participação ' . $m->getId(), ['app' => 'bimcde', 'exception' => $e]);
			}
		}
	}

	/**
	 * Grupo comum que era principal de participações: encerra-as. O Nextcloud não avisa a saída de
	 * cada membro quando o grupo é excluído, e um grupo novo com o mesmo id herdaria o acesso.
	 */
	private function principalGroupDeleted(string $gid): void {
		$actor = $this->session->getUser()?->getUID() ?? $this->serviceAccount->uid();
		foreach ($this->members->findActiveByPrincipal(Member::PRINCIPAL_GROUP, $gid) as $m) {
			try {
				$this->memberService->end($m->getId(), $actor, self::REASON_GROUP_DELETED, true);
			} catch (Throwable $e) {
				$this->logger->error('bimcde: não foi possível encerrar a participação ' . $m->getId(), ['app' => 'bimcde', 'exception' => $e]);
			}
		}
	}

	private function groupDeleted(string $gid): void {
		$pid = ManagedGroups::projectIdOf($gid);
		if ($pid === null) {
			$this->principalGroupDeleted($gid);
			return;
		}
		if (Compensation::isRollingBack()) {
			return;
		}
		try {
			$project = $this->projects->find($pid);
		} catch (DoesNotExistException) {
			return;
		}
		$actor = $this->session->getUser()?->getUID();
		$this->audit->log($pid, $actor, 'group.deleted_external', 'group', $gid, []);
		$this->repair->repair($project, false, false, $actor ?? $this->serviceAccount->uid());
	}
}
