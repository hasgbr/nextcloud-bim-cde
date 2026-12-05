<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\TrashEntry;
use OCP\App\IAppManager;
use OCP\Files\ISetupManager;
use OCP\IL10N;
use OCP\IUserSession;
use OCP\Server;
use Psr\Container\ContainerExceptionInterface;
use Throwable;

/**
 * Acesso à lixeira da conta de serviço pela API do app `files_trashbin` (`ITrashManager`).
 *
 * Essa API é do próprio app `files_trashbin`, não da OCP: não há garantia entre versões
 * (docs/research/nc35-trash-1.10.md §2.1). Por isso ela só é resolvida aqui, de forma preguiçosa
 * e com a checagem de que o app está ativo; o resto do app nunca a injeta no construtor.
 *
 * **Listar** funciona na requisição de qualquer usuário. **Restaurar** não: o `files_trashbin`
 * usa o usuário da sessão PHP, não o dono do item (§2.3). Por isso `restore` só roda em
 * processo de linha de comando (cron), como o `occ trashbin:restore`, e a sessão do processo
 * é trocada para a conta de serviço e devolvida no fim.
 */
class TrashGateway {
	private const APP = 'files_trashbin';
	private const MANAGER = 'OCA\\Files_Trashbin\\Trash\\ITrashManager';

	public function __construct(
		private readonly IAppManager $apps,
		private readonly ISetupManager $setup,
		private readonly IUserSession $session,
		private readonly ServiceAccount $account,
		private readonly IL10N $l,
	) {
	}

	/** Se o app da lixeira está ativo para a conta de serviço. */
	public function available(): bool {
		try {
			return interface_exists(self::MANAGER) && $this->apps->isEnabledForUser(self::APP, $this->account->user());
		} catch (Throwable) {
			return false;
		}
	}

	/**
	 * Itens de raiz da lixeira da conta de serviço, o mais recente primeiro.
	 *
	 * @psalm-suppress UndefinedDocblockClass
	 * @return list<TrashEntry>
	 * @throws ProjectException se a lixeira não está disponível
	 */
	public function list(): array {
		$manager = $this->manager();
		$this->setup->setupForUser($this->account->user());
		$out = [];
		foreach ($manager->listTrashRoot($this->account->user()) as $item) {
			if ($item->isRootItem()) {
				$out[] = $this->entry($item);
			}
		}
		return $out;
	}

	/**
	 * Item de raiz pelo identificador estável `{trashName, fileId}` (os dois precisam casar).
	 *
	 * @throws ProjectException se a lixeira não está disponível
	 */
	public function find(string $trashName, int $fileId): ?TrashEntry {
		$item = $this->item($trashName, $fileId);
		return $item === null ? null : $this->entry($item);
	}

	/**
	 * Restaura o item como a conta de serviço. Só em processo CLI (ver a descrição da classe).
	 * O `files_trashbin` descarta o resultado da restauração, então quem chama confere depois.
	 *
	 * @psalm-suppress UndefinedDocblockClass
	 * @throws ProjectException fora do CLI, sem a lixeira ou se o item não existe mais
	 */
	public function restore(TrashEntry $entry): void {
		if (PHP_SAPI !== 'cli') {
			throw new ProjectException($this->l->t('Restoring from the project trash only runs in the background job (cron).'), ProjectException::FAILED);
		}
		$item = $this->item($entry->trashName, $entry->fileId);
		if ($item === null) {
			throw new ProjectException($this->l->t('The item is no longer in the trash.'), ProjectException::NOT_FOUND);
		}
		$manager = $this->manager();
		$cde = $this->account->user();
		$previous = $this->session->getUser();
		$this->setup->tearDown();
		$this->setup->setupForUser($cde);
		$this->session->setUser($cde);
		try {
			$manager->restoreItem($item);
		} finally {
			$this->session->setUser($previous);
			$this->setup->tearDown();
			if ($previous !== null) {
				$this->setup->setupForUser($previous);
			}
		}
	}

	/**
	 * @psalm-suppress UndefinedDocblockClass classes do app files_trashbin (carregadas só se ativo)
	 * @return ?\OCA\Files_Trashbin\Trash\ITrashItem
	 */
	private function item(string $trashName, int $fileId): ?object {
		if ($trashName === '' || $trashName === '.' || $trashName === '..' || str_contains($trashName, '/') || $fileId <= 0) {
			return null;
		}
		$manager = $this->manager();
		$this->setup->setupForUser($this->account->user());
		$item = $manager->getTrashRootItem($this->account->user(), $trashName);
		if ($item === null || !$item->isRootItem() || (int)$item->getId() !== $fileId) {
			return null;
		}
		return $item;
	}

	/**
	 * @psalm-suppress UndefinedDocblockClass
	 * @param \OCA\Files_Trashbin\Trash\ITrashItem $item
	 */
	private function entry(object $item): TrashEntry {
		return new TrashEntry(
			ltrim($item->getTrashPath(), '/'),
			(int)$item->getId(),
			$item->getName(),
			$item->getOriginalLocation(),
			$item->getDeletedTime(),
			$item->getDeletedBy()?->getUID(),
			(int)$item->getSize(),
			$item->getMimetype(),
			$item->getType() === 'dir',
		);
	}

	/**
	 * @psalm-suppress UndefinedDocblockClass
	 * @return \OCA\Files_Trashbin\Trash\ITrashManager
	 * @throws ProjectException
	 */
	private function manager(): object {
		if (!$this->available()) {
			throw new ProjectException($this->l->t('The trash bin app is disabled for the service account.'), ProjectException::FAILED);
		}
		try {
			/** @var object $manager */
			$manager = Server::get(self::MANAGER);
		} catch (ContainerExceptionInterface $e) {
			throw new ProjectException($this->l->t('The trash bin app is disabled for the service account.'), ProjectException::FAILED, $e);
		}
		return $manager;
	}
}
