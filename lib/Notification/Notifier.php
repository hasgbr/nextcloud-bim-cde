<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCA\BimCde\AppInfo\Application;
use OCP\L10N\IFactory;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Texto das notificações do app, no idioma de quem as recebe. Por ora só o alerta aos admins de
 * exclusão bloqueada de conta protegida (1.10); as demais notificações entram na fase 4.
 */
class Notifier implements INotifier {
	public function __construct(
		private readonly IFactory $l10nFactory,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('CDE BIM');
	}

	/** @throws UnknownNotificationException */
	public function prepare(INotification $notification, string $languageCode): INotification {
		if ($notification->getApp() !== Application::APP_ID) {
			throw new UnknownNotificationException();
		}
		$l = $this->l10nFactory->get(Application::APP_ID, $languageCode);
		switch ($notification->getSubject()) {
			case 'account_deletion_blocked':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('Deletion of the protected account "%s" was blocked', [(string)($p['account'] ?? '')]));
				$notification->setParsedMessage($l->t('Attempt by "%s". The account holds the files of the CDE projects and must never be deleted or transferred.', [(string)($p['actor'] ?? '')]));
				return $notification;
			case 'trash_restored':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('"%1$s" was restored in project %2$s', [(string)($p['name'] ?? ''), (string)($p['project'] ?? '')]));
				return $notification;
			case 'trash_restore_failed':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('"%1$s" could not be restored in project %2$s', [(string)($p['name'] ?? ''), (string)($p['project'] ?? '')]));
				$notification->setParsedMessage($l->t('The item may have expired from the trash or the destination is unavailable. See the project audit.'));
				return $notification;
		}
		throw new UnknownNotificationException();
	}
}
