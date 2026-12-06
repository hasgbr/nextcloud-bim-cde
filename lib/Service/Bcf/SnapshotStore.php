<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Model\BcfDefaults;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;

/**
 * Imagens dos pontos de vista (`IAppData`, pasta `bcf-snapshots/`). Só PNG e JPEG, conferidos pelo
 * conteúdo (nunca pelo que o cliente diz), com limite de tamanho. O nome do arquivo é o GUID do
 * ponto de vista, já validado como UUID.
 */
class SnapshotStore {
	public const MAX_BYTES = 4_000_000;
	private const FOLDER = 'bcf-snapshots';

	public function __construct(
		private readonly IAppData $appData,
	) {
	}

	/**
	 * Decodifica o base64 do cliente e confere o tipo pelos bytes iniciais.
	 *
	 * @return array{0: string, 1: string} conteúdo e tipo (`png` ou `jpg`)
	 * @throws ODataException
	 */
	public static function decode(string $base64): array {
		if (strlen($base64) > (int)(self::MAX_BYTES * 4 / 3) + 8) {
			throw new ODataException('Snapshot too large');
		}
		$bytes = base64_decode($base64, true);
		if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
			throw new ODataException('Invalid snapshot data');
		}
		return [$bytes, self::typeOf($bytes) ?? throw new ODataException('Snapshot must be PNG or JPEG')];
	}

	/** `png`, `jpg` ou null, pelos bytes iniciais. */
	public static function typeOf(string $bytes): ?string {
		if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
			return 'png';
		}
		if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
			return 'jpg';
		}
		return null;
	}

	public static function mime(string $type): string {
		return $type === 'png' ? 'image/png' : 'image/jpeg';
	}

	/**
	 * Grava a imagem do ponto de vista. Devolve o nome interno usado em `snapshot_path`.
	 *
	 * Nunca substitui uma imagem que já existe: quem grava e depois desfaz (transação que falhou)
	 * apaga só o que criou, e uma requisição concorrente não perde a imagem da outra.
	 *
	 * @throws \RuntimeException se já existe uma imagem com esse nome
	 */
	public function save(string $viewpointGuid, string $bytes, string $type): string {
		$name = $viewpointGuid . '.' . $type;
		$folder = $this->folder(true);
		if ($folder->fileExists($name)) {
			throw new \RuntimeException('Snapshot already exists: ' . $name);
		}
		$folder->newFile($name, $bytes);
		return $name;
	}

	/**
	 * Grava a imagem sob um nome novo (GUID aleatório que ainda não existe) e devolve o nome. Usada na
	 * importação: o GUID do ponto de vista vem de fora e pode colidir com uma imagem órfã ou com a de
	 * outra requisição simultânea, e o nome em `snapshot_path` pode ser qualquer um no formato aceito.
	 */
	public function saveFresh(string $bytes, string $type): string {
		$folder = $this->folder(true);
		for ($i = 0; $i < 5; $i++) {
			$name = BcfDefaults::guid() . '.' . $type;
			if (!$folder->fileExists($name)) {
				$folder->newFile($name, $bytes);
				return $name;
			}
		}
		throw new \RuntimeException('No free snapshot name');
	}

	/** @return ?array{0: string, 1: string} conteúdo e tipo MIME */
	public function load(string $name): ?array {
		if (preg_match('/^[0-9a-f-]{36}\.(png|jpg)$/', $name, $m) !== 1) {
			return null;
		}
		try {
			$folder = $this->folder(false);
			if ($folder === null || !$folder->fileExists($name)) {
				return null;
			}
			return [$folder->getFile($name)->getContent(), self::mime($m[1])];
		} catch (NotFoundException) {
			return null;
		}
	}

	public function delete(?string $name): void {
		if ($name === null || preg_match('/^[0-9a-f-]{36}\.(png|jpg)$/', $name) !== 1) {
			return;
		}
		try {
			$folder = $this->folder(false);
			if ($folder !== null && $folder->fileExists($name)) {
				$folder->getFile($name)->delete();
			}
		} catch (NotFoundException) {
		}
	}

	private function folder(bool $create): ?ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $create ? $this->appData->newFolder(self::FOLDER) : null;
		}
	}
}
