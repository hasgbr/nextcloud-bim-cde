<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Ifc;

/**
 * Leitor do cabeçalho de um arquivo IFC em formato STEP físico (ISO 10303-21), sem dependências do Nextcloud.
 *
 * Só olha a seção `HEADER;` … `ENDSEC;` (nos primeiros bytes do arquivo): o suficiente para saber o esquema
 * (`FILE_SCHEMA`), a descrição da visão (`FILE_DESCRIPTION`) e o programa que gerou o arquivo
 * (`FILE_NAME`). Nome do autor e da organização do cabeçalho **não** são devolvidos: são dados pessoais que
 * o app não precisa guardar.
 *
 * Não valida o corpo (`DATA;`) nem executa nada do arquivo.
 */
final class StepHeader {
	/** Quantos bytes do início do arquivo bastam para o cabeçalho (os de verdade têm poucas centenas). */
	public const MAX_BYTES = 65536;

	/** Famílias de esquema que o app oferece para restringir uma obra. */
	public const KNOWN_FAMILIES = ['IFC2X3', 'IFC4', 'IFC4X3'];

	/**
	 * @param string $head início do arquivo (até {@see self::MAX_BYTES} bytes)
	 * @return array{schemas: list<string>, families: list<string>, descriptions: list<string>, system: ?string}|null
	 *                                                                                                                `null` se não é um STEP com cabeçalho legível
	 */
	public static function parse(string $head): ?array {
		$text = ltrim(self::withoutComments(self::withoutBom($head)));
		if (!preg_match('/^ISO-10303-21\s*;/i', $text)) {
			return null;
		}
		if (!preg_match('/\bHEADER\s*;(.*?)\bENDSEC\s*;/is', $text, $m)) {
			return null;
		}
		$entities = self::entities($m[1]);
		$schemas = [];
		foreach (self::strings($entities['FILE_SCHEMA'][0] ?? []) as $s) {
			$schemas[] = strtoupper(trim($s));
		}
		$schemas = array_values(array_unique(array_filter($schemas, static fn (string $s) => $s !== '')));
		if ($schemas === []) {
			return null;
		}
		$descriptions = array_values(array_filter(array_map('trim', self::strings($entities['FILE_DESCRIPTION'][0] ?? [])), static fn (string $s) => $s !== ''));
		$fileName = $entities['FILE_NAME'] ?? [];
		$system = isset($fileName[5]) && is_string($fileName[5]) && trim($fileName[5]) !== '' ? trim($fileName[5]) : null;
		return [
			'schemas' => $schemas,
			'families' => array_values(array_unique(array_map([self::class, 'family'], $schemas))),
			'descriptions' => $descriptions,
			'system' => $system !== null ? mb_substr($system, 0, 120) : null,
		];
	}

	/**
	 * Família do esquema: `IFC4X3_ADD2` e `IFC4X3_RC4` são `IFC4X3`; `IFC2X3`, `IFC4` e os demais ficam como estão.
	 */
	public static function family(string $schema): string {
		$s = strtoupper(trim($schema));
		return str_starts_with($s, 'IFC4X3') ? 'IFC4X3' : $s;
	}

	private static function withoutBom(string $s): string {
		return str_starts_with($s, "\xEF\xBB\xBF") ? substr($s, 3) : $s;
	}

	/** Tira os comentários `/* … *​/` (inclusive dentro de strings: no cabeçalho IFC isso não ocorre). */
	private static function withoutComments(string $s): string {
		return (string)preg_replace('~/\*.*?\*/~s', ' ', $s);
	}

	/**
	 * `NOME(arg, arg…);` de cada entidade do cabeçalho, com os argumentos já em PHP.
	 *
	 * @return array<string, list<mixed>>
	 */
	private static function entities(string $header): array {
		$out = [];
		$len = strlen($header);
		$i = 0;
		while ($i < $len) {
			if (!preg_match('/\G\s*([A-Z_][A-Z0-9_]*)\s*\(/i', $header, $m, 0, $i)) {
				break;
			}
			$name = strtoupper($m[1]);
			$i += strlen($m[0]) - 1; // fica em '('
			$args = self::parseList($header, $i);
			if ($args === null) {
				break;
			}
			if (!isset($out[$name])) {
				$out[$name] = $args;
			}
			// pula até o ';' que fecha a entidade
			$semi = strpos($header, ';', $i);
			if ($semi === false) {
				break;
			}
			$i = $semi + 1;
		}
		return $out;
	}

	/**
	 * Lê `( … )` a partir de `$i` (que aponta para o `(`); deixa `$i` logo depois do `)`.
	 *
	 * @return list<mixed>|null
	 */
	private static function parseList(string $s, int &$i, int $depth = 0): ?array {
		if ($depth > 8 || ($s[$i] ?? '') !== '(') {
			return null;
		}
		$len = strlen($s);
		$i++;
		$items = [];
		while ($i < $len) {
			$c = $s[$i];
			if ($c === ')') {
				$i++;
				return $items;
			}
			if ($c === ',' || ctype_space($c)) {
				$i++;
				continue;
			}
			if ($c === "'") {
				$value = '';
				$i++;
				while ($i < $len) {
					if ($s[$i] === "'") {
						if (($s[$i + 1] ?? '') === "'") {
							$value .= "'";
							$i += 2;
							continue;
						}
						break;
					}
					$value .= $s[$i];
					$i++;
				}
				if ($i >= $len) {
					return null;
				}
				$i++; // aspa que fecha
				$items[] = $value;
				continue;
			}
			if ($c === '(') {
				$sub = self::parseList($s, $i, $depth + 1);
				if ($sub === null) {
					return null;
				}
				$items[] = $sub;
				continue;
			}
			// número, enumeração, `$` ou `*`
			$start = $i;
			while ($i < $len && !in_array($s[$i], [',', ')', '('], true) && !ctype_space($s[$i])) {
				$i++;
			}
			$items[] = substr($s, $start, $i - $start);
		}
		return null;
	}

	/**
	 * Só as strings de uma lista (aceita um valor solto no lugar da lista).
	 *
	 * @param mixed $value
	 * @return list<string>
	 */
	private static function strings(mixed $value): array {
		if (is_string($value)) {
			return [$value];
		}
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $v) {
			array_push($out, ...self::strings($v));
		}
		return $out;
	}
}
