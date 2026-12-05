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
use OCP\Files\Events\BeforeDirectFileDownloadEvent;
use OCP\Files\IRootFolder;
use OCP\IL10N;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Obra sensível: o link de download direto (`remote.php/direct/<token>`) é anônimo e vale até
 * 24 h, e o Nextcloud não o submete ao `RestrictInteractionEvent`. Este listener o recusa para
 * arquivos dentro de uma obra sensível. Falha segura: se não der para decidir, recusa.
 *
 * @template-implements IEventListener<Event>
 */
class SensitiveDirectDownloadListener implements IEventListener {
	public function __construct(
		private readonly SensitiveProjectService $sensitive,
		private readonly IRootFolder $rootFolder,
		private readonly IUserSession $session,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof BeforeDirectFileDownloadEvent) {
			return;
		}
		$uid = $this->session->getUser()?->getUID();
		try {
			if ($uid === null) {
				throw new \RuntimeException('sem usuário na sessão');
			}
			$node = $this->rootFolder->getUserFolder($uid)->get($event->getPath());
			$project = $this->sensitive->sensitiveProjectOf($node->getId());
			if ($project === null) {
				return;
			}
			$this->sensitive->auditBlocked($project, $uid, $node->getId());
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha ao checar a obra sensível; link direto bloqueado', ['app' => 'bimcde', 'exception' => $e]);
		}
		$event->setSuccessful(false);
		$event->setErrorMessage($this->l->t('This project is marked as sensitive: public links, e-mail and federated shares are not allowed.'));
	}
}
