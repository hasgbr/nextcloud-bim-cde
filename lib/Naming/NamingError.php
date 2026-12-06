<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Naming;

/**
 * Um problema encontrado num nome de arquivo, neutro de idioma (o texto é montado por `NamingMessages`).
 */
final class NamingError {
	public const MISSING = 'missing';
	public const EXTRA = 'extra';
	public const INVALID = 'invalid';
	public const EMPTY_NAME = 'empty_name';

	public function __construct(
		/** MISSING, EXTRA, INVALID ou EMPTY_NAME */
		public readonly string $kind,
		/** chave do campo (`null` para EXTRA e EMPTY_NAME) */
		public readonly ?string $field = null,
		/** valor lido no nome */
		public readonly ?string $value = null,
	) {
	}
}
