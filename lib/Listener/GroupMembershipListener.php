<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\GroupSyncService;
use OCA\BimCde\Service\ManagedGroups;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Group\Events\UserAddedEvent;
use OCP\Group\Events\UserRemovedEvent;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reage a mudanças de composição de grupos do Nextcloud:
 *
 * - grupo gerenciado (`bimcde-*`) alterado **fora** do app → auditoria `group.external_change`
 *   (o repair desfaz; o app não reverte aqui para não brigar com outro processo);
 * - grupo que é principal de uma participação → ressincroniza as obras afetadas, para que quem
 *   entrou no grupo ganhe o acesso e quem saiu o perca.
 *
 * Falhas são registradas e nunca interrompem a operação de grupo original.
 *
 * @template-implements IEventListener<Event>
 */
class GroupMembershipListener implements IEventListener {
	public function __construct(
		private readonly MemberMapper $members,
		private readonly GroupSyncService $groupSync,
		private readonly AuditService $audit,
		private readonly IUserSession $session,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof UserAddedEvent && !$event instanceof UserRemovedEvent) {
			return;
		}
		try {
			$gid = $event->getGroup()->getGID();
			$pid = ManagedGroups::projectIdOf($gid);
			if ($pid !== null) {
				if (!GroupSyncService::isSyncing()) {
					$this->audit->log($pid, $this->session->getUser()?->getUID(), 'group.external_change', 'group', $gid, [
						'change' => $event instanceof UserAddedEvent ? 'added' : 'removed',
						'user' => $event->getUser()->getUID(),
					]);
				}
				return;
			}
			$projects = [];
			foreach ($this->members->findActiveByPrincipal(Member::PRINCIPAL_GROUP, $gid) as $m) {
				$projects[$m->getProjectId()] = true;
			}
			foreach (array_keys($projects) as $projectId) {
				$this->groupSync->sync($projectId);
			}
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao tratar mudança de grupo', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
