<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCA\BimCde\AppInfo\Application;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Notification\IManager;

/**
 * Cria e retira notificações do app. Assunto e parâmetros são **neutros de idioma** (códigos, uids,
 * GUIDs); o texto sai no idioma de quem recebe, em `Notifier::prepare`.
 */
class NotificationSender {
	public function __construct(
		private readonly IManager $manager,
		private readonly ITimeFactory $time,
	) {
	}

	/**
	 * @param string $subject chave do assunto (até 63 caracteres)
	 * @param array<string, mixed> $params
	 */
	public function send(string $uid, string $subject, array $params, string $objectType, string $objectId): void {
		$n = $this->manager->createNotification();
		$n->setApp(Application::APP_ID)
			->setUser($uid)
			->setDateTime($this->time->getDateTime())
			->setObject($objectType, $objectId)
			->setSubject($subject, $params);
		$this->manager->notify($n);
	}

	/** Retira a notificação de um assunto sobre um objeto (ex.: o aviso de comentário que virou menção). */
	public function retract(string $uid, string $subject, string $objectType, string $objectId): void {
		$n = $this->manager->createNotification();
		$n->setApp(Application::APP_ID)->setUser($uid)->setObject($objectType, $objectId)->setSubject($subject);
		$this->manager->markProcessed($n);
	}
}
