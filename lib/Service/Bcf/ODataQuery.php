<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use DateTimeImmutable;
use OCA\BimCde\Exception\ODataException;

/**
 * Subconjunto de OData que a lista de apontamentos aceita (BCF-API 3.0, etapa 3.2).
 *
 * - `$filter`: condições ligadas por `and` (não há `or` nem parênteses de agrupamento):
 *   `campo eq|ne|gt|ge|lt|le valor`, com `valor` entre aspas simples (`''` escapa uma aspa), uma data
 *   ISO 8601 ou `null`; e `labels/any(l:l eq 'x')`.
 * - `$orderby`: `campo [asc|desc]`, separados por vírgula.
 * - `$top` (1 a 500) e `$skip` (≥ 0).
 *
 * Os nomes de campo vêm de uma lista fechada, e os valores nunca viram SQL: o chamador os passa
 * como parâmetros do QueryBuilder. Qualquer outra coisa é recusada com `ODataException`.
 */
final class ODataQuery {
	/** Campo → tipo. Os nomes são também os das colunas de `bimcde_topics`. */
	public const FIELDS = [
		'topic_status' => 'string',
		'topic_type' => 'string',
		'priority' => 'string',
		'assigned_to' => 'string',
		'creation_author' => 'string',
		'modified_author' => 'string',
		'stage' => 'string',
		'server_assigned_id' => 'string',
		'title' => 'string',
		'creation_date' => 'date',
		'modified_date' => 'date',
		'due_date' => 'date',
	];

	public const MAX_TOP = 500;
	public const DEFAULT_TOP = 100;
	private const MAX_FILTER_LENGTH = 1000;
	private const MAX_CLAUSES = 12;
	private const OPS = ['eq' => '=', 'ne' => '!=', 'gt' => '>', 'ge' => '>=', 'lt' => '<', 'le' => '<='];

	/**
	 * @return array{conditions: list<array{field: string, op: string, value: string|int|null}>, labels: list<string>}
	 * @throws ODataException
	 */
	public static function parseFilter(?string $filter): array {
		$out = ['conditions' => [], 'labels' => []];
		if ($filter === null || trim($filter) === '') {
			return $out;
		}
		if (strlen($filter) > self::MAX_FILTER_LENGTH) {
			throw new ODataException('$filter is too long');
		}
		$clauses = self::splitAnd($filter);
		if (count($clauses) > self::MAX_CLAUSES) {
			throw new ODataException('$filter has too many conditions');
		}
		foreach ($clauses as $clause) {
			if (preg_match("/^labels\/any\(\s*([A-Za-z_]\w*)\s*:\s*\\1\s+eq\s+'((?:[^']|'')*)'\s*\)$/", $clause, $m) === 1) {
				$out['labels'][] = self::unquote($m[2]);
				continue;
			}
			if (preg_match('/^([a-z_]+)\s+(eq|ne|gt|ge|lt|le)\s+(.+)$/s', $clause, $m) !== 1 || !isset(self::FIELDS[$m[1]])) {
				throw new ODataException('Unsupported $filter condition');
			}
			[, $field, $op, $raw] = $m;
			$raw = trim($raw);
			if ($raw === 'null') {
				if ($op !== 'eq' && $op !== 'ne') {
					throw new ODataException('null only works with eq and ne');
				}
				$out['conditions'][] = ['field' => $field, 'op' => $op, 'value' => null];
				continue;
			}
			if (self::FIELDS[$field] === 'date') {
				$out['conditions'][] = ['field' => $field, 'op' => $op, 'value' => self::date(trim($raw, "'"))];
				continue;
			}
			if (!in_array($op, ['eq', 'ne'], true)) {
				throw new ODataException('Only eq and ne work on text fields');
			}
			if (preg_match("/^'((?:[^']|'')*)'$/s", $raw, $q) !== 1) {
				throw new ODataException('Text values go between single quotes');
			}
			$value = self::unquote($q[1]);
			if (strlen($value) > 255) {
				throw new ODataException('Value too long');
			}
			$out['conditions'][] = ['field' => $field, 'op' => $op, 'value' => $value];
		}
		return $out;
	}

	/** Operador SQL de um operador OData já validado por `parseFilter`. */
	public static function sqlOperator(string $op): string {
		return self::OPS[$op] ?? throw new ODataException('Unsupported operator');
	}

	/**
	 * @return list<array{field: string, dir: string}>
	 * @throws ODataException
	 */
	public static function parseOrderBy(?string $orderBy): array {
		if ($orderBy === null || trim($orderBy) === '') {
			return [['field' => 'creation_date', 'dir' => 'DESC']];
		}
		$out = [];
		foreach (explode(',', $orderBy) as $part) {
			if (preg_match('/^\s*([a-z_]+)(?:\s+(asc|desc))?\s*$/i', $part, $m) !== 1 || !isset(self::FIELDS[$m[1]])) {
				throw new ODataException('Unsupported $orderby');
			}
			$out[] = ['field' => $m[1], 'dir' => strtoupper($m[2] ?? 'asc')];
		}
		if (count($out) > 3) {
			throw new ODataException('$orderby has too many fields');
		}
		return $out;
	}

	/** @throws ODataException */
	public static function top(?string $top): int {
		if ($top === null || $top === '') {
			return self::DEFAULT_TOP;
		}
		if (preg_match('/^\d{1,4}$/', $top) !== 1 || (int)$top < 1 || (int)$top > self::MAX_TOP) {
			throw new ODataException('$top must be between 1 and ' . self::MAX_TOP);
		}
		return (int)$top;
	}

	/** @throws ODataException */
	public static function skip(?string $skip): int {
		if ($skip === null || $skip === '') {
			return 0;
		}
		if (preg_match('/^\d{1,9}$/', $skip) !== 1) {
			throw new ODataException('$skip must be a non-negative integer');
		}
		return (int)$skip;
	}

	/** Data/hora ISO 8601 (com ou sem fuso; sem fuso vale UTC) em segundos Unix. @throws ODataException */
	public static function date(string $value): int {
		if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})?)?$/', $value) !== 1) {
			throw new ODataException('Invalid date');
		}
		try {
			$d = new DateTimeImmutable($value, new \DateTimeZone('UTC'));
		} catch (\Exception) {
			throw new ODataException('Invalid date');
		}
		$errors = DateTimeImmutable::getLastErrors();
		if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
			throw new ODataException('Invalid date');
		}
		return $d->getTimestamp();
	}

	/** @return list<string> */
	private static function splitAnd(string $filter): array {
		$clauses = [];
		$current = '';
		$inQuote = false;
		$depth = 0;
		$len = strlen($filter);
		for ($i = 0; $i < $len; $i++) {
			$c = $filter[$i];
			if ($c === "'") {
				$inQuote = !$inQuote; // '' dentro de um valor alterna duas vezes e não muda o resultado
			} elseif (!$inQuote) {
				if ($c === '(') {
					$depth++;
				} elseif ($c === ')') {
					if (--$depth < 0) {
						throw new ODataException('Unbalanced parentheses');
					}
				} elseif ($depth === 0 && preg_match('/\G\s+and\s+/i', $filter, $m, 0, $i) === 1) {
					$clauses[] = trim($current);
					$current = '';
					$i += strlen($m[0]) - 1;
					continue;
				}
			}
			$current .= $c;
		}
		if ($inQuote || $depth !== 0) {
			throw new ODataException('Unbalanced quotes or parentheses');
		}
		$clauses[] = trim($current);
		foreach ($clauses as $clause) {
			if ($clause === '') {
				throw new ODataException('Empty condition');
			}
			// "or" e "not" fora de aspas não existem neste subconjunto
			if (preg_match('/\s(or|not)\s/i', ' ' . preg_replace("/'(?:[^']|'')*'/", "''", $clause) . ' ') === 1) {
				throw new ODataException('Only "and" is supported');
			}
		}
		return $clauses;
	}

	private static function unquote(string $s): string {
		return str_replace("''", "'", $s);
	}
}
