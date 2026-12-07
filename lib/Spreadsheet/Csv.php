<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Spreadsheet;

use InvalidArgumentException;

/**
 * Leitura e escrita de CSV (RFC 4180) para as trocas de planilha do app (plano de entregas, troca de metadados).
 *
 * - **Escrita:** vírgula, CRLF, BOM UTF-8 (planilhas abrem acentos certo) e proteção contra injeção de fórmula:
 *   uma célula de texto que começa com `=`, `+`, `-`, `@`, tab ou CR ganha um apóstrofo na frente.
 * - **Leitura:** aceita vírgula, ponto e vírgula (o padrão das planilhas em pt_BR) ou tab, detectados na primeira
 *   linha; aceita BOM e arquivos em Windows-1252; devolve o apóstrofo de proteção ao valor original; recusa
 *   arquivos grandes demais ou mal formados.
 */
final class Csv {
	public const MAX_BYTES = 4 * 1024 * 1024;
	public const MAX_ROWS = 5001;
	public const MAX_COLUMNS = 40;

	/**
	 * @param list<list<string>> $rows
	 */
	public static function write(array $rows): string {
		$out = "\xEF\xBB\xBF";
		foreach ($rows as $row) {
			$out .= implode(',', array_map(self::field(...), $row)) . "\r\n";
		}
		return $out;
	}

	/** Um campo, com aspas quando precisa e sem poder virar fórmula. */
	public static function field(string $value): string {
		if (preg_match('/^[=+\-@\t\r]/', $value) === 1) {
			$value = "'" . $value;
		}
		return preg_match('/[",\r\n;\t]/', $value) === 1 ? '"' . str_replace('"', '""', $value) . '"' : $value;
	}

	/**
	 * @return list<list<string>> linhas (a primeira costuma ser o cabeçalho); linhas totalmente vazias são ignoradas
	 * @throws InvalidArgumentException se o arquivo é grande demais, tem aspas abertas ou colunas demais
	 */
	public static function read(string $content): array {
		if (strlen($content) > self::MAX_BYTES) {
			throw new InvalidArgumentException('too_large');
		}
		if (str_starts_with($content, "\xEF\xBB\xBF")) {
			$content = substr($content, 3);
		}
		if (!mb_check_encoding($content, 'UTF-8')) {
			$converted = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
			if ($converted === false) {
				throw new InvalidArgumentException('bad_encoding');
			}
			$content = $converted;
		}
		$delimiter = self::delimiter($content);
		$rows = [];
		$row = [];
		$field = '';
		$quoted = false;
		$inQuotes = false;
		$len = strlen($content);
		for ($i = 0; $i < $len; $i++) {
			$c = $content[$i];
			if ($inQuotes) {
				if ($c === '"') {
					if (($content[$i + 1] ?? '') === '"') {
						$field .= '"';
						$i++;
					} else {
						$inQuotes = false;
					}
				} else {
					$field .= $c;
				}
				continue;
			}
			if ($c === '"' && $field === '' && !$quoted) {
				$inQuotes = true;
				$quoted = true;
			} elseif ($c === $delimiter) {
				$row[] = self::cell($field, $quoted);
				$field = '';
				$quoted = false;
				if (count($row) >= self::MAX_COLUMNS) {
					throw new InvalidArgumentException('too_many_columns');
				}
			} elseif ($c === "\n" || $c === "\r") {
				if ($c === "\r" && ($content[$i + 1] ?? '') === "\n") {
					$i++;
				}
				$row[] = self::cell($field, $quoted);
				self::push($rows, $row);
				$row = [];
				$field = '';
				$quoted = false;
			} else {
				$field .= $c;
			}
		}
		if ($inQuotes) {
			throw new InvalidArgumentException('unterminated_quote');
		}
		if ($field !== '' || $row !== []) {
			$row[] = self::cell($field, $quoted);
			self::push($rows, $row);
		}
		return $rows;
	}

	/** @param list<list<string>> $rows */
	private static function push(array &$rows, array $row): void {
		if (array_filter($row, static fn (string $v) => $v !== '') === []) {
			return;
		}
		if (count($rows) >= self::MAX_ROWS) {
			throw new InvalidArgumentException('too_many_rows');
		}
		$rows[] = $row;
	}

	/** Tira o apóstrofo que a escrita pôs antes de um valor que parecia fórmula. */
	private static function cell(string $value, bool $quoted): string {
		if (preg_match("/^'[=+\\-@\t\r]/", $value) === 1) {
			return substr($value, 1);
		}
		return $quoted ? $value : trim($value);
	}

	/** Separador da primeira linha (fora de aspas): `;`, tab ou vírgula (padrão). */
	private static function delimiter(string $content): string {
		$counts = [',' => 0, ';' => 0, "\t" => 0];
		$in = false;
		$len = min(strlen($content), 8192);
		for ($i = 0; $i < $len; $i++) {
			$c = $content[$i];
			if ($c === '"') {
				$in = !$in;
			} elseif (!$in && ($c === "\n" || $c === "\r")) {
				break;
			} elseif (!$in && isset($counts[$c])) {
				$counts[$c]++;
			}
		}
		arsort($counts);
		$best = array_key_first($counts);
		return $counts[$best] > 0 ? $best : ',';
	}
}
