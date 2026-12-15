<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCA\BimCde\AppInfo\Application;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

/**
 * Texto das notificações do app, no idioma de quem as recebe: alertas de conta protegida e da lixeira
 * (fase 1) e as notificações de apontamentos, participações, contêineres e pacotes (fase 4). O banco
 * guarda só códigos, uids e GUIDs; os textos, os rótulos de situação e de papel e os nomes das pessoas
 * são montados aqui, a cada leitura, no idioma do destinatário. A matriz evento × destinatário está em
 * `docs/notifications.md`.
 */
class Notifier implements INotifier {
	public function __construct(
		private readonly IFactory $l10nFactory,
		private readonly MessageBuilder $messages,
		private readonly Recipients $recipients,
	) {
	}

	public function getID(): string {
		return Application::APP_ID;
	}

	public function getName(): string {
		return $this->l10nFactory->get(Application::APP_ID)->t('CDE BIM');
	}

	/** @throws UnknownNotificationException|AlreadyProcessedException */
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
			case 'app_reconciled':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject(!empty($p['window'])
					? $l->t('CDE BIM was off for a while and has reconciled the projects')
					: $l->t('CDE BIM reconciled the projects after an update'));
				$notification->setParsedMessage($l->n(
					'%n item to review. See Administration › Overview or run: occ bimcde:reconcile --json',
					'%n items to review. See Administration › Overview or run: occ bimcde:reconcile --json',
					(int)($p['findings'] ?? 0),
				));
				return $notification;
			case 'trash_restored':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('"%1$s" was restored in project %2$s', [(string)($p['name'] ?? ''), (string)($p['project'] ?? '')]));
				return $notification;
			case 'integrity_warning':
				$p = $notification->getSubjectParameters();
				if (!$this->recipients->isAdmin($notification->getUser(), (int)($p['project_id'] ?? 0))) {
					throw new AlreadyProcessedException();
				}
				$notification->setParsedSubject($l->n(
					'Integrity check of project %s: %n problem found',
					'Integrity check of project %s: %n problems found',
					(int)($p['count'] ?? 0),
					[(string)($p['project'] ?? '')],
				));
				$notification->setParsedMessage($l->t('Files of the controlled areas differ from what was recorded. See the Audit tab of the project and the runbook.'));
				return $notification;
			case 'trash_restore_failed':
				$p = $notification->getSubjectParameters();
				$notification->setParsedSubject($l->t('"%1$s" could not be restored in project %2$s', [(string)($p['name'] ?? ''), (string)($p['project'] ?? '')]));
				$notification->setParsedMessage($l->t('The item may have expired from the trash or the destination is unavailable. See the project audit.'));
				return $notification;
		}
		if (!$this->recipients->mayRead($notification->getUser(), $notification->getSubject(), $notification->getSubjectParameters())) {
			// perdeu o acesso à obra depois do envio: o aviso (com título) some em vez de ser mostrado
			throw new AlreadyProcessedException();
		}
		$message = $this->messages->build($notification->getSubject(), $notification->getSubjectParameters(), $l);
		if ($message !== null) {
			$notification->setParsedSubject($message->subject);
			$notification->setRichSubject($message->format, $message->rich);
			if ($message->link !== null) {
				$notification->setLink($message->link);
			}
			if ($message->message !== null) {
				$notification->setParsedMessage($message->message);
			}
			return $notification;
		}
		throw new UnknownNotificationException();
	}
}
