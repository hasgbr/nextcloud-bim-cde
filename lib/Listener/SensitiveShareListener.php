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
use OCP\IUserSession;
use OCP\Share\Events\BeforeShareCreatedEvent;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Impede links públicos, e-mail e compartilhamento federado dentro de uma obra sensível
 * (ISO-16). O Nextcloud aborta a criação do share quando o evento tem erro e a propagação é
 * interrompida (`Share20\Manager::createShare`).
 *
 * Se a checagem em si falhar, **bloqueia** o compartilhamento externo (falha segura): é melhor
 * recusar um link do que expor uma obra sensível.
 *
 * @template-implements IEventListener<Event>
 */
class SensitiveShareListener implements IEventListener {
	public function __construct(
		private readonly SensitiveProjectService $sensitive,
		private readonly IUserSession $session,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeShareCreatedEvent) {
			return;
		}
		$share = $event->getShare();
		if (!$this->sensitive->isExternalType($share->getShareType())) {
			return;
		}
		try {
			$project = $this->sensitive->sensitiveProjectOf($share->getNode());
			if ($project === null) {
				return;
			}
			$this->sensitive->auditBlocked($project, $this->session->getUser()?->getUID() ?? $share->getSharedBy(), $share->getShareType(), $share->getNode()->getId());
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao checar a obra sensível; compartilhamento externo bloqueado', ['exception' => $e]);
		}
		$event->setError($this->l->t('This project is marked as sensitive: public links, e-mail and federated shares are not allowed.'));
		$event->stopPropagation();
	}
}
