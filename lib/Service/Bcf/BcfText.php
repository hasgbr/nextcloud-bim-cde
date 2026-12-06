<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

/**
 * Texto livre dos apontamentos: sem caracteres de controle (o NUL derruba o INSERT no PostgreSQL e os
 * demais não existem em XML 1.0, o que deixaria o `.bcfzip` exportado inválido) e sem espaços nas pontas.
 */
final class BcfText {
	/** Tira os controles (menos tabulação e quebras de linha) e apara as pontas. */
	public static function clean(string $value): string {
		return trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value));
	}
}
