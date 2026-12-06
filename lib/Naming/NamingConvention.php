<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Naming;

use InvalidArgumentException;

/**
 * Convenção de nomenclatura de uma obra: delimitador e lista ordenada de campos. Guardada em
 * `settings['naming']` da obra, em formato neutro de idioma (a lista de códigos é dado, não tradução).
 */
final class NamingConvention {
	public const DELIMITERS = ['-', '_'];
	public const MAX_FIELDS = 12;
	public const MAX_CODES = 500;

	/**
	 * @param list<NamingField> $fields
	 * @throws InvalidArgumentException configuração inválida (mensagens em inglês; a API as traduz)
	 */
	public function __construct(
		public readonly string $delimiter,
		public readonly array $fields,
	) {
		if (!in_array($delimiter, self::DELIMITERS, true)) {
			throw new InvalidArgumentException('delimiter');
		}
		if ($fields === [] || count($fields) > self::MAX_FIELDS) {
			throw new InvalidArgumentException('fields');
		}
		$seen = [];
		foreach ($fields as $f) {
			if (preg_match('/^[a-z][a-z0-9_]{0,31}$/', $f->key) !== 1 || isset($seen[$f->key])) {
				throw new InvalidArgumentException('key');
			}
			$seen[$f->key] = true;
			if ($f->min < 1 || $f->max < $f->min || $f->max > 64 || !in_array($f->charset, NamingField::CHARSETS, true)) {
				throw new InvalidArgumentException('length');
			}
			if (count($f->codes) > self::MAX_CODES) {
				throw new InvalidArgumentException('codes');
			}
			foreach ($f->codes as $code) {
				// um código com o delimitador partiria o nome em campos a mais
				if ($code === '' || mb_strlen($code) > 64 || str_contains($code, $this->delimiter) || preg_match('/[^A-Za-z0-9]/', $code) === 1) {
					throw new InvalidArgumentException('codes');
				}
			}
			if (mb_strlen($f->labelPt) > 64 || mb_strlen($f->labelEn) > 64 || ($f->labelPt === '' && $f->labelEn === '')) {
				throw new InvalidArgumentException('label');
			}
		}
	}

	/** Convenção padrão (originada da obra `$projectCode`): `Obra-Originador-Volume-Nível-Tipo-Disciplina-Número`. */
	public static function default(string $projectCode): self {
		return new self('-', [
			new NamingField('project', 'Obra', 'Project', true, [$projectCode]),
			new NamingField('originator', 'Originador', 'Originator', true, [], 'upper_alnum', 2, 6),
			new NamingField('volume', 'Volume', 'Volume', true, [], 'upper_alnum', 2, 2),
			new NamingField('level', 'Nível', 'Level', true, [], 'upper_alnum', 2, 3),
			new NamingField('type', 'Tipo', 'Type', true, ['DR', 'M2', 'M3', 'SP', 'RP', 'CA', 'SH', 'SC']),
			new NamingField('discipline', 'Disciplina', 'Discipline', true, ['A', 'S', 'E', 'M', 'H', 'C', 'L', 'G', 'Z']),
			new NamingField('number', 'Número', 'Number', true, [], 'digits', 4, 4),
		]);
	}

	/**
	 * @param array<mixed> $data formato de `toArray()`
	 * @throws InvalidArgumentException
	 */
	public static function fromArray(array $data): self {
		$fields = [];
		foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $f) {
			if (!is_array($f)) {
				throw new InvalidArgumentException('fields');
			}
			$codes = is_array($f['codes'] ?? null) ? array_values(array_filter($f['codes'], 'is_string')) : [];
			$fields[] = new NamingField(
				is_string($f['key'] ?? null) ? $f['key'] : '',
				is_string($f['label_pt'] ?? null) ? trim($f['label_pt']) : '',
				is_string($f['label_en'] ?? null) ? trim($f['label_en']) : '',
				($f['required'] ?? true) !== false,
				$codes,
				is_string($f['charset'] ?? null) ? $f['charset'] : 'upper_alnum',
				is_int($f['min'] ?? null) ? $f['min'] : 1,
				is_int($f['max'] ?? null) ? $f['max'] : 16,
			);
		}
		return new self(is_string($data['delimiter'] ?? null) ? $data['delimiter'] : '-', $fields);
	}

	/** @return array{delimiter: string, fields: list<array<string, mixed>>} */
	public function toArray(): array {
		return ['delimiter' => $this->delimiter, 'fields' => array_map(static fn (NamingField $f) => $f->toArray(), $this->fields)];
	}
}
