<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Activity\ActivityTypes;
use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Event\BimCdeEvent;
use OCA\BimCde\Notification\DeliveryPlanner;
use OCP\Activity\IManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Publica no app Activity (fluxo e e-mail) os mesmos avisos do sino (etapa 4.3). Quem recebe é o
 * `DeliveryPlanner`; se o usuário quer aparecer no fluxo e/ou receber e-mail de cada tipo é escolha
 * dele (Configurações pessoais › Notificações), aplicada pelo próprio app Activity.
 *
 * @template-implements IEventListener<Event>
 */
class ActivityListener implements IEventListener {
	public function __construct(
		private readonly DeliveryPlanner $planner,
		private readonly IManager $activity,
		private readonly ITimeFactory $time,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BimCdeEvent) {
			return;
		}
		foreach ($this->planner->plan($event) as $d) {
			$type = ActivityTypes::forSubject($d->subject);
			if ($type === null) {
				continue;
			}
			try {
				$a = $this->activity->generateEvent();
				$a->setApp(Application::APP_ID)
					->setType($type)
					->setAffectedUser($d->uid)
					->setAuthor($d->actor ?? '')
					->setTimestamp($this->time->getTime())
					->setSubject($d->subject, $d->params)
					// o Activity guarda o id do objeto como número: a obra é o objeto (o link está no texto)
					->setObject('bimcde_project', $d->projectId, (string)($d->params['project'] ?? ''));
				$this->activity->publish($a);
			} catch (Throwable $e) {
				$this->logger->warning('bimcde: falha ao registrar a atividade de ' . $d->subject, ['exception' => $e]);
			}
		}
	}
}
