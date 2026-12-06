<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

use OCP\EventDispatcher\IEventDispatcher;
use Psr\Log\LoggerInterface;

/**
 * Dispara os eventos do app. Um ouvinte com defeito (ex.: notificação que falha) nunca pode desfazer
 * nem quebrar a ação do usuário, que já foi gravada: a falha vai para o log e a ação segue.
 */
class EventBus {
	public function __construct(
		private readonly IEventDispatcher $dispatcher,
		private readonly LoggerInterface $logger,
	) {
	}

	public function publish(BimCdeEvent $event): void {
		try {
			$this->dispatcher->dispatchTyped($event);
		} catch (\Throwable $e) {
			$this->logger->error('bimcde: listener of ' . $event::class . ' failed', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
