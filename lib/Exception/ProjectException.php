<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Exception;

use RuntimeException;
use Throwable;

/**
 * Erro de regra de negócio com mensagem **já traduzida** para quem fez a ação (UI, OCS, occ).
 * `getKind()` orienta o código HTTP/saída: INVALID → 400, NOT_FOUND → 404, CONFLICT → 409,
 * FAILED → 500 (operação desfeita), TOO_LARGE → 413.
 */
class ProjectException extends RuntimeException {
	public const INVALID = 1;
	public const NOT_FOUND = 2;
	public const CONFLICT = 3;
	public const FAILED = 4;
	/** Corpo maior que o limite configurado (HTTP 413). */
	public const TOO_LARGE = 5;

	public function __construct(
		string $translatedMessage,
		private readonly int $kind,
		?Throwable $previous = null,
	) {
		parent::__construct($translatedMessage, $kind, $previous);
	}

	public function getKind(): int {
		return $this->kind;
	}
}
