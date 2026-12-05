<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Service\SensitiveProjectService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\IL10N;
use OCP\Interaction\Actions\ShareAction;
use OCP\Interaction\InteractionRestrictedException;
use OCP\Interaction\Receivers\CircleReceiver;
use OCP\Interaction\Receivers\DeckReceiver;
use OCP\Interaction\Receivers\EmailReceiver;
use OCP\Interaction\Receivers\LinkReceiver;
use OCP\Interaction\Receivers\RemoteGroupReceiver;
use OCP\Interaction\Receivers\RemoteUserReceiver;
use OCP\Interaction\Receivers\RoomReceiver;
use OCP\Interaction\Resources\NodeResource;
use OCP\Interaction\RestrictInteractionEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Impede links públicos, e-mail, federação, Teams, Talk e Deck dentro de uma obra sensível
 * (ISO-16). Usa `RestrictInteractionEvent` (NC 34.0.2+): é o único veto de compartilhamento
 * cuja mensagem traduzida chega ao usuário (`GenericShareException` com 403) e cobre criação,
 * atualização e reshare. Destinatários internos (usuário e grupo, inclusive os grupos
 * `bimcde-*` do próprio app) não são restringidos aqui.
 *
 * Se a checagem em si falhar, **bloqueia** (falha segura): é melhor recusar um link do que
 * expor uma obra sensível.
 *
 * @template-implements IEventListener<Event>
 */
class SensitiveShareListener implements IEventListener {
	/** Destinatários que saem do servidor ou são anônimos. */
	private const EXTERNAL_RECEIVERS = [
		LinkReceiver::class,
		EmailReceiver::class,
		RemoteUserReceiver::class,
		RemoteGroupReceiver::class,
		CircleReceiver::class,
		RoomReceiver::class,
		DeckReceiver::class,
	];

	public function __construct(
		private readonly SensitiveProjectService $sensitive,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof RestrictInteractionEvent || !$event->action instanceof ShareAction || !$this->hasExternalReceiver($event)) {
			return;
		}
		$blocked = false;
		try {
			foreach ($event->resources as $resource) {
				if (!$resource instanceof NodeResource) {
					continue;
				}
				$project = $this->sensitive->sensitiveProjectOf($resource->nodeId);
				if ($project !== null) {
					$this->sensitive->auditBlocked($project, $event->userId, $resource->nodeId);
					$blocked = true;
				}
			}
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao checar a obra sensível; compartilhamento externo bloqueado', ['exception' => $e]);
			$blocked = true;
		}
		if ($blocked) {
			throw new InteractionRestrictedException(
				'Sensitive project: external sharing is not allowed.',
				$this->l->t('This project is marked as sensitive: public links, e-mail and federated shares are not allowed.'),
			);
		}
	}

	private function hasExternalReceiver(RestrictInteractionEvent $event): bool {
		foreach ($event->receivers as $receiver) {
			foreach (self::EXTERNAL_RECEIVERS as $class) {
				if ($receiver instanceof $class) {
					return true;
				}
			}
		}
		return false;
	}
}
