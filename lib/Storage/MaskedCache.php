<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Storage;

use OC\Files\Cache\Wrapper\CacheWrapper;
use OCP\Files\Cache\ICache;

/**
 * Aplica a máscara às entradas de cache da montagem (camada 2, ADR-001).
 *
 * É o que o PROPFIND, a interface e o cliente de sync leem. As permissões gravadas no filecache
 * **não** são alteradas: a máscara vale só na leitura; senão contaminaria o dono e os outros
 * usuários (o filecache é do storage do dono).
 *
 * API privada (`OC\Files\Cache\Wrapper\CacheWrapper`): permitida só em `lib/Storage/` (ADR-001).
 */
class MaskedCache extends CacheWrapper {
	public function __construct(
		ICache $cache,
		private readonly MaskPolicy $policy,
	) {
		parent::__construct($cache);
	}

	#[\Override]
	protected function formatCacheEntry($entry) {
		if (isset($entry['permissions'])) {
			$entry['scan_permissions'] ??= $entry['permissions'];
			$entry['permissions'] &= $this->policy->maskFor((string)$entry['path']);
		}
		return $entry;
	}
}
