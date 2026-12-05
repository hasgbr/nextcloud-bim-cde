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
use OCP\Interaction\Receivers\GroupReceiver;
use OCP\Interaction\Receivers\UserReceiver;
use OCP\Interaction\Resources\NodeResource;
use OCP\Interaction\RestrictInteractionEvent;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Impede links públicos, e-mail, federação, Teams, Talk, Deck e qualquer destinatário que não seja
 * usuário ou grupo interno dentro de uma obra sensível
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
	/** Únicos destinatários liberados: contas e grupos do próprio servidor. */
	private const INTERNAL_RECEIVERS = [
		UserReceiver::class,
		GroupReceiver::class,
	];

	public function __construct(
		private readonly SensitiveProjectService $sensitive,
		private readonly IL10N $l,
		private readonly IUserSession $session,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof RestrictInteractionEvent || !$event->action instanceof ShareAction || !$this->hasNonInternalReceiver($event)) {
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
					// o evento do dono da pasta vem primeiro; o ator real é quem está na sessão
					$this->sensitive->auditBlocked($project, $this->session->getUser()?->getUID() ?? $event->userId, $resource->nodeId);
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

	/**
	 * Lista de permitidos: qualquer destinatário que não seja usuário ou grupo interno (inclusive
	 * tipos criados por outros apps) ou a ausência de destinatários exige a checagem da obra.
	 */
	private function hasNonInternalReceiver(RestrictInteractionEvent $event): bool {
		if ($event->receivers === []) {
			return true;
		}
		foreach ($event->receivers as $receiver) {
			$internal = false;
			foreach (self::INTERNAL_RECEIVERS as $class) {
				if ($receiver instanceof $class) {
					$internal = true;
					break;
				}
			}
			if (!$internal) {
				return true;
			}
		}
		return false;
	}
}
