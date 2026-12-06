<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Bcf\Import;

use ZipArchive;

/**
 * Um `.bcfzip` aberto para leitura, com as defesas de um arquivo que veio de fora.
 *
 * **Nada é extraído para o disco**: cada entrada é lida em memória, com teto, e só pelo nome que o
 * leitor pediu. Mesmo assim o pacote é recusado inteiro quando uma entrada tem nome perigoso
 * (`..`, caminho absoluto, letra de unidade, NUL), quando há entradas demais, quando o total
 * declarado ou a razão de compressão de uma entrada é absurda (zip-bomb) ou quando um XML traz
 * `DOCTYPE`/entidades (XXE e "billion laughs"). O tamanho declarado no zip pode mentir, por isso
 * toda leitura é limitada por `getFromIndex($i, $max + 1)`.
 */
final class BcfPackage {
	public const MAX_ARCHIVE_BYTES = 256 * 1024 * 1024;
	public const MAX_ENTRIES = 30000;
	public const MAX_TOTAL_UNCOMPRESSED = 1024 * 1024 * 1024;
	public const MAX_XML_BYTES = 20 * 1024 * 1024;
	public const MAX_SNAPSHOT_BYTES = 4_000_000;
	public const MAX_JSON_BYTES = 5 * 1024 * 1024;
	/** Razão máxima tamanho/compactado de uma entrada grande (texto compacta bem, mas não 1000×). */
	private const MAX_RATIO = 1000;
	private const RATIO_FLOOR = 1024 * 1024;

	/** @var array<string, int> nome normalizado → índice no zip */
	private array $index = [];
	/** @var array<string, string> nome em minúsculas → nome normalizado (busca sem diferenciar caixa) */
	private array $lower = [];

	private function __construct(
		private readonly ZipArchive $zip,
	) {
	}

	/**
	 * @throws BcfImportException
	 */
	public static function open(string $path): self {
		$size = @filesize($path);
		if ($size === false) {
			throw new BcfImportException(BcfImportException::NOT_A_ZIP, 'File not readable');
		}
		if ($size > self::MAX_ARCHIVE_BYTES) {
			throw new BcfImportException(BcfImportException::TOO_LARGE, 'Archive too large');
		}
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::RDONLY) !== true) {
			throw new BcfImportException(BcfImportException::NOT_A_ZIP, 'Not a zip file');
		}
		$pkg = new self($zip);
		$pkg->scan();
		return $pkg;
	}

	public function __destruct() {
		@$this->zip->close();
	}

	/** @return list<string> nomes das entradas (arquivos, sem pastas) */
	public function names(): array {
		return array_keys($this->index);
	}

	public function has(string $name): bool {
		return isset($this->index[$name]);
	}

	/** Nome da entrada ignorando maiúsculas, ou null. */
	public function find(string $name): ?string {
		return isset($this->index[$name]) ? $name : ($this->lower[strtolower($name)] ?? null);
	}

	/**
	 * Lê uma entrada com teto de tamanho.
	 *
	 * @throws BcfImportException se passar do teto
	 */
	public function read(string $name, int $max): ?string {
		$i = $this->index[$name] ?? null;
		if ($i === null) {
			return null;
		}
		$data = $this->zip->getFromIndex($i, $max + 1);
		if ($data === false) {
			return null;
		}
		if (strlen($data) > $max) {
			throw new BcfImportException(BcfImportException::TOO_LARGE, 'Entry too large: ' . $name);
		}
		return $data;
	}

	/**
	 * Lê um XML; recusa DOCTYPE/entidades.
	 *
	 * @throws BcfImportException
	 */
	public function readXml(string $name): ?string {
		$xml = $this->read($name, self::MAX_XML_BYTES);
		if ($xml === null) {
			return null;
		}
		if (str_starts_with($xml, "\xEF\xBB\xBF")) {
			$xml = substr($xml, 3);
		}
		if (stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
			throw new BcfImportException(BcfImportException::UNSAFE, 'XML with DOCTYPE or entities is not accepted: ' . $name);
		}
		return $xml;
	}

	/** @throws BcfImportException */
	private function scan(): void {
		$n = $this->zip->numFiles;
		if ($n > self::MAX_ENTRIES) {
			throw new BcfImportException(BcfImportException::TOO_LARGE, 'Too many entries');
		}
		$total = 0;
		for ($i = 0; $i < $n; $i++) {
			$stat = $this->zip->statIndex($i);
			if ($stat === false) {
				throw new BcfImportException(BcfImportException::NOT_A_ZIP, 'Corrupt archive');
			}
			$name = self::normalize((string)$stat['name']);
			if ($name === null) {
				throw new BcfImportException(BcfImportException::UNSAFE, 'Unsafe entry name');
			}
			if ($name === '' || str_ends_with($name, '/')) {
				continue; // pasta
			}
			$size = (int)$stat['size'];
			$comp = (int)$stat['comp_size'];
			$total += $size;
			if ($total > self::MAX_TOTAL_UNCOMPRESSED) {
				throw new BcfImportException(BcfImportException::TOO_LARGE, 'Archive expands too much');
			}
			if ($size > self::RATIO_FLOOR && $comp > 0 && intdiv($size, $comp) > self::MAX_RATIO) {
				throw new BcfImportException(BcfImportException::UNSAFE, 'Suspicious compression ratio');
			}
			$this->index[$name] = $i;
			$this->lower[strtolower($name)] ??= $name;
		}
		if ($this->index === []) {
			throw new BcfImportException(BcfImportException::NOT_BCF, 'Empty archive');
		}
	}

	/**
	 * Nome seguro (barras normais, sem `..`, sem caminho absoluto, sem letra de unidade, sem NUL
	 * nem caracteres de controle), ou null se perigoso.
	 */
	public static function normalize(string $name): ?string {
		if ($name === '' || preg_match('/[\x00-\x1F]/', $name) === 1) {
			return null;
		}
		$name = str_replace('\\', '/', $name);
		if (str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name) === 1) {
			return null;
		}
		foreach (explode('/', $name) as $part) {
			if ($part === '..') {
				return null;
			}
		}
		return $name;
	}
}
