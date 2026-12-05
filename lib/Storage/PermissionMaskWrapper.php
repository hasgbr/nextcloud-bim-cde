<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Storage;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\BimCde\AppInfo\Application;
use OCP\Constants;
use OCP\Files\Cache\ICache;
use OCP\Files\ForbiddenException;
use OCP\Files\Storage\IStorage;
use OCP\L10N\IFactory;
use OCP\Server;
use Psr\Log\LoggerInterface;

/**
 * Máscara de permissões numa montagem de share (camada 2, ADR-001; etapa 1.6).
 *
 * Só **retira** permissões: tudo é AND com as permissões do storage interno, e nada é concedido.
 * A máscara de cada caminho vem da MaskPolicy (regras da obra para o usuário que vê a montagem).
 *
 * Duas linhas de defesa (ADR-001, achado 1):
 * 1. as permissões expostas (getPermissions, is*, getMetaData, getDirectoryContent, getCache)
 *    já saem mascaradas, e o DAV, a View e o gerenciador de shares negam antes de chegar aqui;
 * 2. toda operação de escrita confere a máscara **antes** de delegar e lança ForbiddenException
 *    (403) se não puder; isso cobre também writeStream, copyFromStorage e moveFromStorage, que o
 *    Wrapper base repassa direto ao storage interno.
 *
 * As duas precisam concordar (achado 2): uma negação só na segunda linha, dentro de um rename via
 * DAV, vira 500 em vez de 403.
 *
 * API privada (`OC\Files\Storage\Wrapper\Wrapper`): permitida só em `lib/Storage/` (ADR-001).
 */
class PermissionMaskWrapper extends Wrapper {
	private MaskPolicy $policy;

	/**
	 * @param array{storage: IStorage, policy: MaskPolicy, ...} $parameters
	 */
	public function __construct(array $parameters) {
		parent::__construct($parameters);
		$this->policy = $parameters['policy'];
	}

	/** Normaliza o caminho interno do storage ('' = raiz do share, sem barras nas pontas). */
	private static function norm(string $path): string {
		$path = trim(str_replace('\\', '/', $path), '/');
		return $path === '.' ? '' : $path;
	}

	private static function parentOf(string $path): string {
		$parent = dirname(self::norm($path));
		return ($parent === '.' || $parent === '/') ? '' : $parent;
	}

	/** Arquivo parcial de um upload do WebDAV (`<nome>.ocTransferId<n>.part`). */
	private static function isPartialFile(string $path): bool {
		return preg_match('/\.ocTransferId\d+\.part$/i', $path) === 1;
	}

	/** Arquivo parcial virando o arquivo final, na mesma pasta. */
	private static function isPartialFileMove(string $source, string $target): bool {
		return self::isPartialFile($source) && self::parentOf($source) === self::parentOf($target);
	}

	private function maskFor(string $path): int {
		return $this->policy->maskFor(self::norm($path));
	}

	private function allowed(string $path, int $bits): bool {
		return ($this->maskFor($path) & $bits) === $bits;
	}

	/** Exige CREATE no pai (alvo novo) ou UPDATE no próprio alvo (já existe). */
	private function assertWritableTarget(string $path): void {
		$ok = $this->getWrapperStorage()->file_exists($path)
			? $this->allowed($path, Constants::PERMISSION_UPDATE)
			: $this->allowed(self::parentOf($path), Constants::PERMISSION_CREATE);
		if (!$ok) {
			$this->deny($path);
		}
	}

	private function assertAllowed(string $path, int $bits): void {
		if (!$this->allowed($path, $bits)) {
			$this->deny($path);
		}
	}

	private function deny(string $path): never {
		Server::get(LoggerInterface::class)->info('bimcde: escrita negada pela máscara da obra', [
			'app' => Application::APP_ID,
			'path' => self::norm($path),
		]);
		$l = Server::get(IFactory::class)->get(Application::APP_ID);
		throw new ForbiddenException($l->t('This item is read-only by the project rules.'), false);
	}

	// ---- permissões expostas ------------------------------------------------------

	#[\Override]
	public function getPermissions(string $path): int {
		return $this->getWrapperStorage()->getPermissions($path) & $this->maskFor($path);
	}

	#[\Override]
	public function isCreatable(string $path): bool {
		return $this->allowed($path, Constants::PERMISSION_CREATE) && parent::isCreatable($path);
	}

	#[\Override]
	public function isUpdatable(string $path): bool {
		return $this->allowed($path, Constants::PERMISSION_UPDATE) && parent::isUpdatable($path);
	}

	#[\Override]
	public function isDeletable(string $path): bool {
		return $this->allowed($path, Constants::PERMISSION_DELETE) && parent::isDeletable($path);
	}

	#[\Override]
	public function isSharable(string $path): bool {
		return $this->allowed($path, Constants::PERMISSION_SHARE) && parent::isSharable($path);
	}

	#[\Override]
	public function getMetaData(string $path): ?array {
		$data = parent::getMetaData($path);
		if ($data !== null && isset($data['permissions'])) {
			$data['scan_permissions'] ??= $data['permissions'];
			$data['permissions'] &= $this->maskFor($path);
		}
		return $data;
	}

	#[\Override]
	public function getDirectoryContent(string $directory): \Traversable {
		$dir = self::norm($directory);
		foreach (parent::getDirectoryContent($directory) as $data) {
			$child = $dir === '' ? $data['name'] : $dir . '/' . $data['name'];
			$data['scan_permissions'] ??= $data['permissions'];
			$data['permissions'] &= $this->maskFor($child);
			yield $data;
		}
	}

	#[\Override]
	public function getCache(string $path = '', ?IStorage $storage = null): ICache {
		$storage ??= $this;
		return new MaskedCache(parent::getCache($path, $storage), $this->policy);
	}

	// ---- escrita (segunda linha de defesa) ----------------------------------------------

	#[\Override]
	public function mkdir(string $path): bool {
		$this->assertWritableTarget($path);
		return parent::mkdir($path);
	}

	#[\Override]
	public function rmdir(string $path): bool {
		$this->assertAllowed($path, Constants::PERMISSION_DELETE);
		return parent::rmdir($path);
	}

	#[\Override]
	public function unlink(string $path): bool {
		// arquivo parcial de upload que falhou: quem pôde criá-lo pode descartá-lo
		if (self::isPartialFile($path)) {
			$this->assertAllowed(self::parentOf($path), Constants::PERMISSION_CREATE);
		} else {
			$this->assertAllowed($path, Constants::PERMISSION_DELETE);
		}
		return parent::unlink($path);
	}

	#[\Override]
	public function touch(string $path, ?int $mtime = null): bool {
		$this->assertWritableTarget($path);
		return parent::touch($path, $mtime);
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$this->assertWritableTarget($path);
		return parent::file_put_contents($path, $data);
	}

	#[\Override]
	public function fopen(string $path, string $mode) {
		if (!in_array($mode, ['r', 'rb'], true)) {
			$this->assertWritableTarget($path);
		}
		return parent::fopen($path, $mode);
	}

	#[\Override]
	public function writeStream(string $path, $stream, ?int $size = null): int {
		$this->assertWritableTarget($path);
		return parent::writeStream($path, $stream, $size);
	}

	#[\Override]
	public function rename(string $source, string $target): bool {
		// a origem sai do lugar: exige UPDATE e DELETE nela; o destino segue a regra de escrita.
		// Exceção: o arquivo parcial de um upload (PUT do WebDAV) virando o arquivo final na
		// mesma pasta só exige poder escrever o destino, como no PermissionsMask do core.
		if (!self::isPartialFileMove($source, $target)) {
			$this->assertAllowed($source, Constants::PERMISSION_UPDATE | Constants::PERMISSION_DELETE);
		}
		$this->assertWritableTarget($target);
		return parent::rename($source, $target);
	}

	#[\Override]
	public function copy(string $source, string $target): bool {
		$this->assertWritableTarget($target);
		return parent::copy($source, $target);
	}

	#[\Override]
	public function copyFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath, bool $preserveMtime = false): bool {
		if ($sourceStorage === $this) {
			return $this->copy($sourceInternalPath, $targetInternalPath);
		}
		$this->assertWritableTarget($targetInternalPath);
		return parent::copyFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath, $preserveMtime);
	}

	#[\Override]
	public function moveFromStorage(IStorage $sourceStorage, string $sourceInternalPath, string $targetInternalPath): bool {
		if ($sourceStorage === $this) {
			return $this->rename($sourceInternalPath, $targetInternalPath);
		}
		$this->assertWritableTarget($targetInternalPath);
		return parent::moveFromStorage($sourceStorage, $sourceInternalPath, $targetInternalPath);
	}
}
