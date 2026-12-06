<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

/**
 * Acha as menções (`@usuario` ou `@"usuario com espaço"`) no texto de um comentário. Mesma regra
 * da interface (`src/services/mentions.ts`): a menção começa o texto ou vem depois de um separador,
 * então e-mails como `a@b.com` não contam. O resultado são **candidatos**: quem chama confere se
 * a conta existe e participa da obra.
 */
final class MentionParser {
	/** Teto de pessoas notificadas por comentário (evita comentário usado para encher o sino de todos). */
	public const MAX = 20;

	private const PATTERN = '/(?<![\w.@-])@(?:"([^"\n]{1,64})"|([\w.@\'-]{1,64}))/u';

	/**
	 * @return list<string> uids candidatos, sem repetição, na ordem em que aparecem (até `MAX`)
	 */
	public static function uids(string $text): array {
		if (preg_match_all(self::PATTERN, $text, $m, PREG_SET_ORDER) === false) {
			return [];
		}
		$out = [];
		foreach ($m as $hit) {
			$uid = $hit[2] ?? '';
			if ($uid === '') {
				$uid = $hit[1];
			}
			if ($uid !== '' && !in_array($uid, $out, true)) {
				$out[] = $uid;
				if (count($out) >= self::MAX) {
					break;
				}
			}
		}
		return $out;
	}
}
