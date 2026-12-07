<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Workflow;

use OCP\Files\File;
use OCP\Files\Folder;
use RuntimeException;

/**
 * Copia e confere arquivos em stream, sem carregar o conteúdo na memória (arquivos de centenas de MB), e
 * calcula o SHA-256 ao mesmo tempo. Toda cópia do fluxo passa por aqui: a conferência do destino é uma
 * segunda leitura, independente da escrita.
 */
class FileCopier {
	private const CHUNK = 1048576;

	/**
	 * SHA-256 e tamanho do conteúdo de um arquivo.
	 *
	 * @return array{sha256: string, size: int}
	 */
	public function hash(File $file): array {
		$in = $file->fopen('r');
		if (!is_resource($in)) {
			throw new RuntimeException('Cannot read ' . $file->getName());
		}
		try {
			$ctx = hash_init('sha256');
			$size = 0;
			while (!feof($in)) {
				$chunk = fread($in, self::CHUNK);
				if ($chunk === false) {
					throw new RuntimeException('Read error on ' . $file->getName());
				}
				hash_update($ctx, $chunk);
				$size += strlen($chunk);
			}
		} finally {
			fclose($in);
		}
		return ['sha256' => hash_final($ctx), 'size' => $size];
	}

	/**
	 * Copia `$src` para `$dir/$name` (que não pode existir) e confere o destino lendo-o de novo.
	 * Se a conferência falha, a cópia parcial é apagada.
	 *
	 * @return array{file: File, sha256: string, size: int}
	 * @throws RuntimeException se a leitura, a escrita ou a conferência falham
	 */
	public function copy(File $src, Folder $dir, string $name): array {
		$in = $src->fopen('r');
		if (!is_resource($in)) {
			throw new RuntimeException('Cannot read ' . $src->getName());
		}
		$target = null;
		try {
			$target = $dir->newFile($name);
			$out = $target->fopen('w');
			if (!is_resource($out)) {
				throw new RuntimeException('Cannot write ' . $name);
			}
			try {
				$ctx = hash_init('sha256');
				$size = 0;
				while (!feof($in)) {
					$chunk = fread($in, self::CHUNK);
					if ($chunk === false) {
						throw new RuntimeException('Read error on ' . $src->getName());
					}
					if ($chunk === '') {
						continue;
					}
					hash_update($ctx, $chunk);
					$size += strlen($chunk);
					if (fwrite($out, $chunk) !== strlen($chunk)) {
						throw new RuntimeException('Write error on ' . $name);
					}
				}
			} finally {
				fclose($out);
			}
			$sha = hash_final($ctx);
			$written = $this->hash($target);
			if ($written['sha256'] !== $sha || $written['size'] !== $size) {
				throw new RuntimeException('The copy of ' . $name . ' does not match its source');
			}
			return ['file' => $target, 'sha256' => $sha, 'size' => $size];
		} catch (\Throwable $e) {
			try {
				$target?->delete();
			} catch (\Throwable) {
				// a cópia parcial é descartada; se nem isso for possível, o erro original é o que importa
			}
			throw $e;
		} finally {
			fclose($in);
		}
	}
}
