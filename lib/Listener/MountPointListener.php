<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Share\Events\VerifyMountPointEvent;

/**
 * Faz as montagens das obras aparecerem em `/CDE/` na home de cada membro (R-07).
 *
 * Os shares do app são criados com alvo `/CDE/<CÓDIGO> – <área>`. Quando o membro ainda não tem
 * a pasta `/CDE`, o Nextcloud colocaria a montagem na pasta de shares padrão; aqui pedimos que
 * ele crie a pasta (`setCreateParent`, NC ≥ 34). Só age em shares da conta de serviço cujo alvo
 * ainda está em `/CDE`: se o membro moveu a montagem, a escolha dele é respeitada.
 *
 * @template-implements IEventListener<Event>
 */
class MountPointListener implements IEventListener {
	public function __construct(
		private readonly ServiceAccount $serviceAccount,
	) {
	}

	public function handle(Event $event): void {
		if (!$event instanceof VerifyMountPointEvent) {
			return;
		}
		if ($event->getParent() !== ProjectService::MOUNT_PARENT) {
			return;
		}
		if ($event->getShare()->getShareOwner() !== $this->serviceAccount->uid()) {
			return;
		}
		$event->setCreateParent(true);
	}
}
