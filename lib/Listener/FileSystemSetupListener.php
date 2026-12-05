<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Storage\PermissionMaskWrapper;
use OCA\BimCde\Storage\ProjectMountResolver;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Files\Events\BeforeFileSystemSetupEvent;
use OCP\Files\Storage\ISharedStorage;
use OCP\Files\Storage\IStorage;

/**
 * Registra a máscara de storage (camada 2, ADR-001) nas montagens de share de obras legadas.
 *
 * Usa o evento público `BeforeFileSystemSetupEvent::addStorageWrapper` com prioridade 0: o
 * wrapper fica por fora da lixeira e dos demais, de modo que uma escrita negada não chega a
 * eles (spike 0.9, teste 4). Não depende do 3º argumento do callback (IMountPoint), que o
 * evento não garante.
 *
 * @template-implements IEventListener<Event>
 */
class FileSystemSetupListener implements IEventListener {
	public const WRAPPER_NAME = 'bimcde_mask';

	public function __construct(
		private readonly ProjectMountResolver $resolver,
	) {
	}

	#[\Override]
	public function handle(Event $event): void {
		if (!$event instanceof BeforeFileSystemSetupEvent) {
			return;
		}
		$resolver = $this->resolver;
		$event->addStorageWrapper(self::WRAPPER_NAME, static function (string $mountPoint, IStorage $storage) use ($resolver): IStorage {
			if (!$storage->instanceOfStorage(ISharedStorage::class)) {
				return $storage;
			}
			$shared = $storage instanceof ISharedStorage ? $storage
				: (method_exists($storage, 'getInstanceOfStorage') ? $storage->getInstanceOfStorage(ISharedStorage::class) : null);
			if (!$shared instanceof ISharedStorage) {
				return $storage;
			}
			// /<uid>/files/<alvo>/: o primeiro segmento é o usuário que vê a montagem
			$uid = explode('/', trim($mountPoint, '/'))[0];
			$policy = $resolver->policyFor($uid, $shared->getShare());
			return $policy === null ? $storage : new PermissionMaskWrapper(['storage' => $storage, 'policy' => $policy]);
		}, 0);
	}
}
