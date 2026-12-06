<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Bcf\Export;

use RuntimeException;
use ZipArchive;

/**
 * Monta o arquivo `.bcfzip` (BCF-XML 3.0 ou 2.1) a partir dos apontamentos já carregados.
 *
 * Todos os nomes de pasta e arquivo dentro do zip vêm de GUIDs já validados (minúsculas, hex e
 * hífen) e de extensões fixas, nunca de texto do usuário. As imagens entram por arquivo (o
 * `ZipArchive` só as lê ao fechar), para não manter todas na memória.
 *
 * Um ponto de vista de PDF não existe na BCF: sai só como imagem, referência ao documento e
 * o arquivo extra `bimcde-pdf-markup.json` na pasta do apontamento (lido de volta pela importação).
 */
final class BcfZipWriter {
	/** Nome do arquivo extra com as marcações de PDF de um apontamento. */
	public const PDF_MARKUP_FILE = 'bimcde-pdf-markup.json';
	/** Teto do conteúdo de um `.bcfzip` (XML e imagens, sem compactar). */
	public const MAX_BYTES = 512 * 1024 * 1024;

	public function __construct(
		private readonly int $maxBytes = self::MAX_BYTES,
	) {
	}

	/**
	 * @param string $path arquivo de destino (criado ou substituído)
	 * @param string $version `BcfXml::V30` ou `BcfXml::V21`
	 * @param array{code: string, name: string, lists: array<string, list<string>>, topics: iterable<array{topic: array<string, mixed>, comments: list<array<string, mixed>>, viewpoints: list<array<string, mixed>>}>} $bundle
	 *                                                                                                                                                                                                                          `topics` pode ser um gerador: cada apontamento é gravado e solto antes de ler o próximo;
	 *                                                                                                                                                                                                                          cada ponto de vista pode trazer `snapshot_path` (arquivo local) e `snapshot_type` (`png`/`jpg`)
	 * @param callable(string): string $author uid → texto do autor
	 * @throws RuntimeException se o zip não puder ser gravado
	 * @throws \LengthException se o conteúdo passa do teto (`MAX_BYTES`)
	 */
	public function write(string $path, string $version, array $bundle, callable $author): void {
		if (!in_array($version, BcfXml::versions(), true)) {
			throw new RuntimeException('Unsupported BCF version');
		}
		$zip = new ZipArchive();
		if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new RuntimeException('Cannot create the BCF archive');
		}
		// o ZipArchive guarda em memória o que entra por `addFromString` até o `close()`: os XML vão para
		// arquivos temporários (apagados só depois do fechamento) e o total é limitado
		$temps = [];
		$bytes = 0;
		$max = $this->maxBytes;
		$add = static function (string $name, string $content) use ($zip, &$temps, &$bytes, $max): void {
			$bytes += strlen($content);
			if ($bytes > $max) {
				throw new \LengthException('Export too large');
			}
			$tmp = tempnam(sys_get_temp_dir(), 'bcfx');
			if ($tmp === false) {
				throw new RuntimeException('Cannot write a temporary file');
			}
			$temps[] = $tmp;
			if (file_put_contents($tmp, $content) === false || !$zip->addFile($tmp, $name)) {
				throw new RuntimeException('Cannot add an entry to the BCF archive');
			}
		};
		try {
			$users = [];
			$collect = static function (?string $uid) use (&$users, $author): void {
				if ($uid !== null && $uid !== '') {
					$users[$author($uid)] = true;
				}
			};
			$add('bcf.version', BcfXml::version($version));
			$add('project.bcfp', BcfXml::project($version, $bundle['code'], $bundle['name']));
			foreach ($bundle['topics'] as $entry) {
				$topic = $entry['topic'];
				$guid = BcfXml::guid($topic['guid']);
				$collect($topic['creation_author'] ?? null);
				$collect($topic['modified_author'] ?? null);
				$collect($topic['assigned_to'] ?? null);
				foreach ($entry['comments'] as $c) {
					$collect($c['author'] ?? null);
					$collect($c['modified_author'] ?? null);
				}
				$items = [];
				$markups = [];
				foreach ($entry['viewpoints'] as $vp) {
					$vg = BcfXml::guid($vp['guid']);
					$item = ['guid' => $vg, 'index' => $vp['index'] ?? null];
					$size = null;
					if (isset($vp['snapshot_path'])) {
						$type = ($vp['snapshot_type'] ?? 'png') === 'jpg' ? 'jpg' : 'png';
						$item['snapshot_file'] = $vg . '.' . $type;
						$bytes += (int)@filesize($vp['snapshot_path']);
						if ($bytes > $this->maxBytes) {
							throw new \LengthException('Export too large');
						}
						$zip->addFile($vp['snapshot_path'], $guid . '/' . $item['snapshot_file']);
						$size = $type === 'png' ? self::pngSize($vp['snapshot_path']) : null;
					}
					if (($vp['kind'] ?? '3d') === 'pdf') {
						if (is_array($vp['pdf_markup'] ?? null)) {
							$markups[] = ['viewpoint_guid' => $vg, 'document' => $vp['document_name'] ?? null, 'pdf_markup' => $vp['pdf_markup']];
						}
					} else {
						$xml = BcfXml::viewpoint($version, $vp, $size);
						if ($xml !== null) {
							$item['file'] = $vg . '.bcfv';
							$add($guid . '/' . $item['file'], $xml);
						}
					}
					$items[] = $item;
				}
				$add($guid . '/markup.bcf', BcfXml::markup($version, $topic, $entry['comments'], $items, $author));
				if ($markups !== []) {
					$add($guid . '/' . self::PDF_MARKUP_FILE, (string)json_encode(['format' => 'bimcde-pdf-markup', 'version' => 1, 'markups' => $markups], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
				}
			}
			if ($version === BcfXml::V30) {
				$add('extensions.xml', BcfXml::extensions($bundle['lists'], array_keys($users)));
			}
			if (!$zip->close()) {
				throw new RuntimeException('Cannot write the BCF archive');
			}
		} finally {
			foreach ($temps as $tmp) {
				@unlink($tmp);
			}
		}
	}

	/** @return ?array{0: int, 1: int} largura e altura lidas do cabeçalho de um PNG */
	private static function pngSize(string $path): ?array {
		$head = @file_get_contents($path, false, null, 0, 24);
		if ($head === false || strlen($head) < 24 || !str_starts_with($head, "\x89PNG\r\n\x1a\n")) {
			return null;
		}
		$dim = unpack('Nw/Nh', substr($head, 16, 8));
		return is_array($dim) && $dim['w'] > 0 && $dim['h'] > 0 ? [$dim['w'], $dim['h']] : null;
	}
}
