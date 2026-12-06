<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

/**
 * Texto de um aviso já no idioma de quem lê: serve ao sino (`Notifier`) e ao Activity (`Provider`).
 */
final class Message {
	/**
	 * @param string $format frase com `{objetos}` ainda não substituídos (assunto rico)
	 * @param array<string, array<string, string>> $rich objetos ricos por nome (`user`, `highlight`)
	 * @param string $subject a mesma frase em texto simples
	 * @param ?string $link para onde o aviso leva; nulo quando não há (ex.: participação encerrada)
	 * @param ?string $message texto complementar (ex.: o motivo de uma rejeição)
	 */
	public function __construct(
		public readonly string $format,
		public readonly array $rich,
		public readonly string $subject,
		public readonly ?string $link,
		public readonly ?string $message = null,
	) {
	}
}
