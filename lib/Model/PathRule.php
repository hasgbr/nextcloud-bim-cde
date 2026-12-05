<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Regra da camada 2 já normalizada, para o PathRuleResolver.
 *
 * `subject` identifica a quem a regra vale: `role:<papel>`, `team:<id>` ou
 * `role:<papel>@team:<id>` (papel dentro de uma equipe). Ver PathRuleResolver::subjectsFor.
 */
final class PathRule {
	public function __construct(
		public readonly string $subject,
		/** caminho normalizado relativo à raiz da obra; '' = raiz */
		public readonly string $path,
		public readonly int $permissions,
	) {
	}
}
