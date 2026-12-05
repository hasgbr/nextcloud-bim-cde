<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ProtectionUnlockService;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\Notification\IManager as INotificationManager;
use OCP\User\Events\BeforeUserDeletedEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Trava contra a exclusão da conta dona dos arquivos (R-01), registrada com a **maior prioridade**
 * em `BeforeUserDeletedEvent`: roda antes de a lixeira e a limpeza da home do Nextcloud agirem,
 * e a exceção aborta a exclusão sem efeito algum. A interface web, a API OCS e `occ user:delete`
 * passam todos por `User::delete()`.
 *
 * Só uma destrava deliberada em duas etapas (`ProtectionUnlockService`) libera **uma** exclusão.
 * Falha segura: se a checagem em si lançar exceção, a exclusão também é abortada (a exceção sobe).
 * Auditoria e notificação aos admins são melhor-esforço e nunca deixam a exclusão passar.
 *
 * Não cobre `occ files:transfer-ownership`, acesso direto a disco ou banco, nem o app desativado.
 *
 * @template-implements IEventListener<Event>
 */
class ProtectedAccountDeletionListener implements IEventListener {
	public function __construct(
		private readonly ProtectedAccounts $protected,
		private readonly ProtectionUnlockService $unlock,
		private readonly AuditService $audit,
		private readonly INotificationManager $notifications,
		private readonly IGroupManager $groups,
		private readonly IUserSession $session,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeUserDeletedEvent) {
			return;
		}
		$uid = $event->getUser()->getUID();
		if (!$this->protected->isDeletionProtected($uid)) {
			return;
		}
		$actor = $this->session->getUser()?->getUID() ?? 'occ';
		if ($this->unlock->consume($uid)) {
			$this->safely(fn () => $this->audit->log(null, $actor, 'account.deletion_allowed', 'user', $uid));
			return;
		}
		$this->safely(function () use ($uid, $actor): void {
			$this->audit->log(null, $actor, 'account.deletion_blocked', 'user', $uid);
			$this->notifyAdmins($uid, $actor);
		});
		throw new OCSForbiddenException($this->l->t('This account holds the files of the CDE projects and is protected against deletion.'));
	}

	private function notifyAdmins(string $uid, string $actor): void {
		$admins = $this->groups->get('admin')?->getUsers() ?? [];
		foreach ($admins as $admin) {
			$n = $this->notifications->createNotification();
			$n->setApp('bimcde')
				->setUser($admin->getUID())
				->setDateTime($this->time->getDateTime())
				->setObject('account', $uid)
				->setSubject('account_deletion_blocked', ['account' => $uid, 'actor' => $actor]);
			$this->notifications->notify($n);
		}
	}

	private function safely(callable $f): void {
		try {
			$f();
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao registrar a exclusão bloqueada', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
