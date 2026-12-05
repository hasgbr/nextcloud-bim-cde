<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Item de raiz da lixeira da conta de serviço, sem depender das classes do app `files_trashbin`
 * (API do app, não da OCP). O identificador estável é o par `trashName` + `fileId`.
 */
final class TrashEntry {
	/**
	 * @param string $trashName nome na lixeira, `<nome>.d<timestamp>`
	 * @param int $fileId id do arquivo (preservado desde a exclusão)
	 * @param string $name nome original
	 * @param string $location caminho original completo, relativo à home da conta de serviço
	 * @param ?string $deletedBy uid de quem excluiu
	 */
	public function __construct(
		public readonly string $trashName,
		public readonly int $fileId,
		public readonly string $name,
		public readonly string $location,
		public readonly int $deletedAt,
		public readonly ?string $deletedBy,
		public readonly int $size,
		public readonly string $mime,
		public readonly bool $isDir,
	) {
	}
}
