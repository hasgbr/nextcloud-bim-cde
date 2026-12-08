<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Spreadsheet;

use InvalidArgumentException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Escrita e leitura mínimas de planilhas `.xlsx` (Office Open XML), só de texto e números numa única aba
 * (ADR-006: sem biblioteca de planilhas, para manter pequena a superfície de ataque do app).
 *
 * **Escrita:** uma aba com todos os valores como texto embutido (`inlineStr`), sem fórmulas: nada do que o app
 * exporta pode ser executado pela planilha.
 *
 * **Leitura** (arquivo vindo do usuário, tratado como hostil): limite de tamanho do arquivo e de cada parte
 * descompactada (contra *zip bomb*), nenhum nome de parte é usado como caminho de disco, partes XML com `DOCTYPE`/
 * `ENTITY` são recusadas e o XML é lido sem rede. Lê a primeira aba; ignora estilos, fórmulas (só o último valor
 * calculado), imagens e macros. Números chegam como o texto do arquivo (datas, como número de série do Excel).
 */
final class Xlsx {
	public const MAX_BYTES = 4 * 1024 * 1024;
	public const MAX_PART_BYTES = 20 * 1024 * 1024;
	public const MAX_ENTRIES = 200;
	public const MAX_ROWS = 5001;
	public const MAX_COLUMNS = 40;

	private const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	private const NS_REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

	/**
	 * @param list<list<string>> $rows
	 * @param string $sheet nome da aba (até 31 caracteres, sem `[]:*?/\`)
	 * @return string o arquivo `.xlsx`
	 */
	public static function write(array $rows, string $sheet = 'Plan'): string {
		$name = self::text(preg_replace('/[\[\]:*?\/\\\\]/', ' ', $sheet) ?? 'Plan');
		$name = mb_substr(trim($name) === '' ? 'Plan' : $name, 0, 31);
		$sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="' . self::NS . '"><sheetData>';
		foreach ($rows as $r => $row) {
			$sheetXml .= '<row r="' . ($r + 1) . '">';
			foreach (array_values($row) as $c => $value) {
				if ($value === '') {
					continue;
				}
				$t = self::text($value);
				$preserve = $t !== trim($t) || str_contains($t, "\n") ? ' xml:space="preserve"' : '';
				$sheetXml .= '<c r="' . self::column($c) . ($r + 1) . '" t="inlineStr"><is><t' . $preserve . '>' . $t . '</t></is></c>';
			}
			$sheetXml .= '</row>';
		}
		$sheetXml .= '</sheetData></worksheet>';

		$parts = [
			'[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>',
			'_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . self::NS_REL . '/officeDocument" Target="xl/workbook.xml"/></Relationships>',
			'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="' . self::NS . '" xmlns:r="' . self::NS_REL . '"><sheets><sheet name="' . $name . '" sheetId="1" r:id="rId1"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="' . self::NS_REL . '/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
			'xl/worksheets/sheet1.xml' => $sheetXml,
		];
		$tmp = self::tempFile();
		try {
			$zip = new ZipArchive();
			if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
				throw new InvalidArgumentException('cannot_write');
			}
			foreach ($parts as $path => $xml) {
				$zip->addFromString($path, $xml);
			}
			$zip->close();
			return (string)file_get_contents($tmp);
		} finally {
			@unlink($tmp);
		}
	}

	/**
	 * @return list<list<string>> linhas da primeira aba; linhas totalmente vazias são ignoradas
	 * @throws InvalidArgumentException se não é um `.xlsx` legível ou passa dos limites
	 */
	public static function read(string $binary): array {
		if (strlen($binary) > self::MAX_BYTES) {
			throw new InvalidArgumentException('too_large');
		}
		if (!str_starts_with($binary, "PK\x03\x04")) {
			throw new InvalidArgumentException('not_xlsx');
		}
		$tmp = self::tempFile();
		try {
			file_put_contents($tmp, $binary);
			$zip = new ZipArchive();
			if ($zip->open($tmp, ZipArchive::RDONLY) !== true) {
				throw new InvalidArgumentException('not_xlsx');
			}
			try {
				if ($zip->numFiles > self::MAX_ENTRIES) {
					throw new InvalidArgumentException('too_many_entries');
				}
				$sheetPath = self::firstSheetPath($zip);
				$shared = self::sharedStrings($zip);
				return self::sheetRows(self::part($zip, $sheetPath, true) ?? '', $shared);
			} finally {
				$zip->close();
			}
		} finally {
			@unlink($tmp);
		}
	}

	/** Caminho da primeira aba pelo `workbook.xml` e suas relações (cai em `sheet1.xml`). */
	private static function firstSheetPath(ZipArchive $zip): string {
		$default = 'xl/worksheets/sheet1.xml';
		$wb = self::xml(self::part($zip, 'xl/workbook.xml'));
		$rels = self::xml(self::part($zip, 'xl/_rels/workbook.xml.rels'));
		if ($wb === null || $rels === null) {
			return $default;
		}
		$wb->registerXPathNamespace('m', self::NS);
		$sheet = $wb->xpath('//m:sheets/m:sheet[1]');
		$rid = $sheet !== false && isset($sheet[0]) ? (string)$sheet[0]->attributes(self::NS_REL)?->id : '';
		if ($rid === '') {
			return $default;
		}
		foreach ($rels->children('http://schemas.openxmlformats.org/package/2006/relationships') as $rel) {
			// atributos sem prefixo não pertencem a nenhum namespace: attributes('') evita o namespace do filho
			$attrs = $rel->attributes('');
			if ((string)($attrs['Id'] ?? '') === $rid) {
				$target = (string)($attrs['Target'] ?? '');
				$path = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
				// o caminho só serve para procurar dentro do zip; recusa qualquer coisa fora de xl/
				return preg_match('#^xl/[A-Za-z0-9_./-]+$#', $path) === 1 && !str_contains($path, '..') ? $path : $default;
			}
		}
		return $default;
	}

	/** @return list<string> */
	private static function sharedStrings(ZipArchive $zip): array {
		$xml = self::xml(self::part($zip, 'xl/sharedStrings.xml'));
		if ($xml === null) {
			return [];
		}
		$xml->registerXPathNamespace('m', self::NS);
		$out = [];
		foreach ($xml->xpath('//m:si') ?: [] as $si) {
			$si->registerXPathNamespace('m', self::NS);
			// texto simples (<t>) ou formatado (<r><t>…); ignora o fonético (<rPh>)
			$text = '';
			foreach ($si->xpath('./m:t | ./m:r/m:t') ?: [] as $t) {
				$text .= (string)$t;
			}
			$out[] = $text;
			if (count($out) > 200000) {
				throw new InvalidArgumentException('too_large');
			}
		}
		return $out;
	}

	/**
	 * @param list<string> $shared
	 * @return list<list<string>>
	 */
	private static function sheetRows(string $xmlText, array $shared): array {
		$xml = self::xml($xmlText);
		if ($xml === null) {
			throw new InvalidArgumentException('not_xlsx');
		}
		$xml->registerXPathNamespace('m', self::NS);
		$rows = [];
		foreach ($xml->xpath('//m:sheetData/m:row') ?: [] as $rowNode) {
			$rowNode->registerXPathNamespace('m', self::NS);
			$cells = [];
			$next = 0;
			foreach ($rowNode->xpath('./m:c') ?: [] as $c) {
				$ref = (string)$c['r'];
				$col = $ref !== '' ? self::columnIndex($ref) : $next;
				if ($col >= self::MAX_COLUMNS) {
					throw new InvalidArgumentException('too_many_columns');
				}
				$next = $col + 1;
				$cells[$col] = self::cellValue($c, $shared);
			}
			if ($cells === [] || array_filter($cells, static fn (string $v) => $v !== '') === []) {
				continue;
			}
			if (count($rows) >= self::MAX_ROWS) {
				throw new InvalidArgumentException('too_many_rows');
			}
			$line = [];
			for ($i = 0; $i <= max(array_keys($cells)); $i++) {
				$line[] = $cells[$i] ?? '';
			}
			$rows[] = $line;
		}
		return $rows;
	}

	/** @param list<string> $shared */
	private static function cellValue(SimpleXMLElement $c, array $shared): string {
		$c->registerXPathNamespace('m', self::NS);
		$type = (string)$c['t'];
		if ($type === 'inlineStr') {
			$text = '';
			foreach ($c->xpath('./m:is/m:t | ./m:is/m:r/m:t') ?: [] as $t) {
				$text .= (string)$t;
			}
			return $text;
		}
		$v = $c->xpath('./m:v');
		$raw = $v !== false && isset($v[0]) ? (string)$v[0] : '';
		return match ($type) {
			's' => $shared[(int)$raw] ?? '',
			'b' => $raw === '1' ? '1' : '0',
			'e' => '',
			default => $raw,
		};
	}

	/** O conteúdo de uma parte do zip (com limite de tamanho); `null` se não existe e não é obrigatória. */
	private static function part(ZipArchive $zip, string $path, bool $required = false): ?string {
		if ($zip->locateName($path) === false) {
			if ($required) {
				throw new InvalidArgumentException('not_xlsx');
			}
			return null;
		}
		$data = $zip->getFromName($path, self::MAX_PART_BYTES + 1);
		if ($data === false) {
			throw new InvalidArgumentException('not_xlsx');
		}
		if (strlen($data) > self::MAX_PART_BYTES) {
			throw new InvalidArgumentException('too_large');
		}
		return $data;
	}

	/** @throws InvalidArgumentException se tem `DOCTYPE`/`ENTITY` (XML hostil) ou não é XML */
	private static function xml(?string $text): ?SimpleXMLElement {
		if ($text === null) {
			return null;
		}
		if (str_starts_with($text, "\xEF\xBB\xBF")) {
			$text = substr($text, 3);
		}
		// UTF-16/32 escondem "<!DOCTYPE" da busca de bytes abaixo: só se aceitam codificações compatíveis com ASCII
		// (mesma regra da importação BCF); o Excel e as bibliotecas comuns gravam as planilhas em UTF-8
		if (str_starts_with($text, "\xFF\xFE") || str_starts_with($text, "\xFE\xFF") || str_starts_with($text, "\x00\x00\xFE\xFF") || str_contains(substr($text, 0, 4), "\0")) {
			throw new InvalidArgumentException('hostile_xml');
		}
		if (preg_match('/^<\?xml[^>]{0,300}?encoding\s*=\s*["\']([^"\']+)["\']/i', $text, $m) === 1 && !in_array(strtolower($m[1]), ['utf-8', 'us-ascii', 'ascii', 'iso-8859-1', 'latin1', 'windows-1252'], true)) {
			throw new InvalidArgumentException('hostile_xml');
		}
		if (preg_match('/<!(DOCTYPE|ENTITY)/i', $text) === 1) {
			throw new InvalidArgumentException('hostile_xml');
		}
		$prev = libxml_use_internal_errors(true);
		try {
			$xml = simplexml_load_string($text, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($prev);
		}
		if ($xml === false) {
			throw new InvalidArgumentException('not_xlsx');
		}
		return $xml;
	}

	/** Texto seguro para dentro de um elemento XML: sem caracteres de controle proibidos. */
	private static function text(string $value): string {
		$clean = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
		return htmlspecialchars($clean, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	/** Letras da coluna de índice `$i` (0 = A, 26 = AA). */
	private static function column(int $i): string {
		$s = '';
		for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
			$s = chr(65 + ($n - 1) % 26) . $s;
		}
		return $s;
	}

	/** Índice da coluna de uma referência como `C12`. */
	private static function columnIndex(string $ref): int {
		if (preg_match('/^([A-Z]{1,3})\d+$/', strtoupper($ref), $m) !== 1) {
			throw new InvalidArgumentException('not_xlsx');
		}
		$n = 0;
		foreach (str_split($m[1]) as $ch) {
			$n = $n * 26 + (ord($ch) - 64);
		}
		return $n - 1;
	}

	private static function tempFile(): string {
		$tmp = tempnam(sys_get_temp_dir(), 'bimx');
		if ($tmp === false) {
			throw new InvalidArgumentException('cannot_write');
		}
		return $tmp;
	}
}
