<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Bcf\Import;

use RuntimeException;

/** O arquivo não pode ser importado (zip inseguro, grande demais ou sem estrutura BCF). A mensagem é técnica (inglês); o serviço a traduz. */
final class BcfImportException extends RuntimeException {
	public const NOT_A_ZIP = 'not_zip';
	public const UNSAFE = 'unsafe';
	public const TOO_LARGE = 'too_large';
	public const NOT_BCF = 'not_bcf';
	public const UNSUPPORTED = 'unsupported';

	public function __construct(
		private readonly string $kind,
		string $message,
	) {
		parent::__construct($message);
	}

	public function kind(): string {
		return $this->kind;
	}
}
