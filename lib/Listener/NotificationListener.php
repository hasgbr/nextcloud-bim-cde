<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Event\BimCdeEvent;
use OCA\BimCde\Notification\DeliveryPlanner;
use OCA\BimCde\Notification\NotificationSender;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Converte os eventos de domínio em notificações do sino (etapa 4.2). Quem recebe o quê é decidido
 * pelo `DeliveryPlanner` (matriz em `docs/notifications.md`), o mesmo que alimenta o Activity (4.3).
 *
 * @template-implements IEventListener<Event>
 */
class NotificationListener implements IEventListener {
	public function __construct(
		private readonly NotificationSender $sender,
		private readonly DeliveryPlanner $planner,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BimCdeEvent) {
			return;
		}
		// o dispatcher do Nextcloud não isola ouvintes: uma falha com um destinatário não pode impedir os demais
		foreach ($this->planner->plan($event) as $d) {
			try {
				$this->sender->send($d->uid, $d->subject, $d->params, $d->objectType, $d->objectId);
			} catch (Throwable $e) {
				$this->logger->warning('bimcde: falha ao criar a notificação de ' . $d->subject, ['exception' => $e]);
			}
		}
	}
}
