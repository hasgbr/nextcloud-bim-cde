<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Naming;

use OCP\IL10N;

/**
 * Texto dos problemas de nomenclatura, no idioma de quem lê. O nome do campo vem do rótulo da convenção
 * (em pt_BR ou inglês), não da tradução do app.
 */
final class NamingMessages {
	/** Comprimento máximo da lista de códigos mostrada numa mensagem. */
	private const MAX_SHOWN = 12;

	/** @return array{field: ?string, kind: string, value: ?string, message: string} */
	public function describe(NamingError $e, NamingConvention $convention, IL10N $l, string $lang): array {
		$field = null;
		foreach ($convention->fields as $f) {
			if ($f->key === $e->field) {
				$field = $f;
			}
		}
		$label = $field?->label($lang) ?? '';
		$message = match ($e->kind) {
			NamingError::EMPTY_NAME => $l->t('The file name is empty.'),
			NamingError::EXTRA => $l->t('The name has extra parts after the last field: "%s".', [(string)$e->value]),
			NamingError::MISSING => $l->t('Field "%s" is missing.', [$label]),
			default => $this->invalid($field, $label, (string)$e->value, $l),
		};
		return ['field' => $e->field, 'kind' => $e->kind, 'value' => $e->value, 'message' => $message];
	}

	private function invalid(?NamingField $field, string $label, string $value, IL10N $l): string {
		if ($field !== null && $field->codes !== []) {
			$shown = array_slice($field->codes, 0, self::MAX_SHOWN);
			$list = implode(', ', $shown) . (count($field->codes) > self::MAX_SHOWN ? ', …' : '');
			return $l->t('Field "%1$s": "%2$s" is not an accepted code. Accepted: %3$s.', [$label, $value, $list]);
		}
		$rule = match ($field?->charset) {
			'digits' => $l->t('digits only'),
			'letters' => $l->t('letters only'),
			'alnum' => $l->t('letters and digits'),
			default => $l->t('uppercase letters and digits'),
		};
		$min = $field?->min ?? 1;
		$max = $field?->max ?? 16;
		$length = $min === $max ? (string)$min : $min . '–' . $max;
		return $l->t('Field "%1$s": "%2$s" does not match the rule (%3$s, %4$s characters).', [$label, $value, $rule, $length]);
	}
}
