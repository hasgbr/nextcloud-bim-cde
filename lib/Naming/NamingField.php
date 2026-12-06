<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Naming;

/**
 * Um campo do ID do contêiner (ISO 19650-2 §5.1.7: cada campo usa uma lista de códigos acordada).
 *
 * Regra do campo: ou uma **lista de códigos** (`codes`, comparação exata) ou um **conjunto de caracteres**
 * (`charset`: `digits`, `letters`, `upper_alnum` ou `alnum`) com comprimento entre `min` e `max`. Não há
 * expressão regular escrita por quem administra a obra: um padrão arbitrário rodando no servidor a cada
 * arquivo seria um risco de negação de serviço.
 */
final class NamingField {
	public const CHARSETS = ['digits', 'letters', 'upper_alnum', 'alnum'];

	/**
	 * @param list<string> $codes lista fechada; se não vazia, vale no lugar do conjunto de caracteres
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $labelPt,
		public readonly string $labelEn,
		public readonly bool $required = true,
		public readonly array $codes = [],
		public readonly string $charset = 'upper_alnum',
		public readonly int $min = 1,
		public readonly int $max = 16,
	) {
	}

	/** O valor $value é aceito por este campo? */
	public function accepts(string $value): bool {
		if ($this->codes !== []) {
			return in_array($value, $this->codes, true);
		}
		$len = mb_strlen($value);
		if ($len < $this->min || $len > $this->max) {
			return false;
		}
		return match ($this->charset) {
			'digits' => preg_match('/^[0-9]+$/', $value) === 1,
			'letters' => preg_match('/^[A-Za-z]+$/', $value) === 1,
			'alnum' => preg_match('/^[A-Za-z0-9]+$/', $value) === 1,
			default => preg_match('/^[A-Z0-9]+$/', $value) === 1,
		};
	}

	/** Rótulo no idioma `$lang` (`pt_BR` ou outro → inglês; cai no outro idioma se faltar). */
	public function label(string $lang): string {
		$pt = $this->labelPt;
		$en = $this->labelEn;
		return str_starts_with($lang, 'pt') ? ($pt !== '' ? $pt : $en) : ($en !== '' ? $en : $pt);
	}

	/** @return array<string, mixed> */
	public function toArray(): array {
		return [
			'key' => $this->key,
			'label_pt' => $this->labelPt,
			'label_en' => $this->labelEn,
			'required' => $this->required,
			'codes' => $this->codes,
			'charset' => $this->charset,
			'min' => $this->min,
			'max' => $this->max,
		];
	}
}
