<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Db\DueNoticeMapper;
use OCA\BimCde\Event\TopicAssigned;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Reatribuir o apontamento recomeça os avisos de prazo: o novo responsável não recebeu o D-3 nem o D-0 que o
 * anterior recebeu (a chave dos avisos é apontamento + tipo + prazo, sem a pessoa).
 *
 * @template-implements IEventListener<Event>
 */
class DueNoticeResetListener implements IEventListener {
	public function __construct(
		private readonly DueNoticeMapper $notices,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof TopicAssigned) {
			return;
		}
		try {
			$this->notices->deleteByTopic($event->getTopicGuid());
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: falha ao rearmar os avisos de prazo', ['exception' => $e]);
		}
	}
}
