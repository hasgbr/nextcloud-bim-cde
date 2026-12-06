<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Model;

/**
 * Estado de um contêiner de informação (ISO 19650-1 §12). O valor gravado no banco é este código, neutro de
 * idioma; nome e letra exibidos saem de `StateFormatter`, no idioma de quem lê.
 */
enum ContainerState: string {
	case Wip = 'wip';
	case Shared = 'shared';
	case Published = 'published';
	case Archived = 'archived';

	/** @return list<string> os códigos aceitos no banco */
	public static function values(): array {
		return array_map(static fn (self $s) => $s->value, self::cases());
	}
}
