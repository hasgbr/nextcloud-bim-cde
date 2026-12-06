<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

/**
 * Um aviso a entregar a uma pessoa: quem, o quê (assunto e parâmetros **neutros de idioma**) e sobre
 * qual objeto. O sino e o Activity (e o e-mail do Activity) consomem a mesma lista.
 */
final class Delivery {
	/**
	 * @param string $subject chave do assunto, ex. `topic_assigned`
	 * @param array<string, mixed> $params códigos, uids e GUIDs (nunca texto traduzido)
	 */
	public function __construct(
		public readonly string $uid,
		public readonly string $subject,
		public readonly array $params,
		public readonly string $objectType,
		public readonly string $objectId,
		public readonly int $projectId,
		public readonly ?string $actor,
	) {
	}
}
