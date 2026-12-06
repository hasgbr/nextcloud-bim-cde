<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCP\Constants;
use OCP\Files\File;
use OCP\Files\IAppData;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\Files\Storage\ISharedStorage;
use OCP\IAppConfig;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Cache de fragments do visualizador IFC (etapa 2.2, risco R-12).
 *
 * O navegador converte o IFC em "fragments" (`.frag`) e, depois de converter, guarda o resultado
 * aqui para que as próximas aberturas pulem a conversão. Como o `.frag` de um usuário é exibido a
 * outros, ele não é confiável por padrão:
 *
 * - **cache compartilhado** (escopo `s`): só aceita upload de quem pode **alterar** o arquivo de
 *   origem (equipe dona, no WIP) ou tem papel `admin`/`lead` na obra do arquivo;
 * - **cache por usuário** (escopo `u<hash do uid>`): qualquer um que enxerga o arquivo grava o
 *   seu; só o próprio usuário o lê.
 *
 * Tudo fica numa pasta só do IAppData (`fragments/`), porque o `ISimpleFolder` não lista
 * subpastas. O nome é `<escopo>-<fileId>-<etag>.frag`: modificar o arquivo muda o etag e invalida
 * o cache sozinho. Cada entrada tem um `.json` (quem gerou, quando, tamanho) gravado por último.
 * O `fileId` vem do cliente e é sempre resolvido na home do usuário, nunca confiado.
 */
class FragmentCacheService {
	public const SOURCE_SHARED = 'shared';
	public const SOURCE_USER = 'user';
	public const DEFAULT_MAX_MB = 512;
	/** Total que um usuário pode ter no próprio escopo (MB). */
	public const DEFAULT_USER_MAX_MB = 2048;
	/** Teto do cache compartilhado inteiro (todas as obras): impede encher o disco de dados. */
	public const DEFAULT_SHARED_MAX_MB = 4096;
	private const ROOT = 'fragments';
	private const SCOPE_SHARED = 's';

	public function __construct(
		private readonly IAppData $appData,
		private readonly IRootFolder $rootFolder,
		private readonly FileContextService $context,
		private readonly IAppConfig $config,
		private readonly AuditService $audit,
		private readonly LoggerInterface $logger,
	) {
	}

	/** Só `.ifc` tem fragments. */
	public static function supports(string $fileName): bool {
		return strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) === 'ifc';
	}

	/** O etag vira parte do nome do arquivo no cache: só caracteres seguros. */
	public static function validEtag(string $etag): bool {
		return preg_match('/^[A-Za-z0-9]{8,64}$/', $etag) === 1;
	}

	/**
	 * O arquivo que o usuário enxerga, ou null (inexistente, invisível ou sem leitura).
	 */
	public function visibleFile(string $uid, int $fileId): ?File {
		$node = $this->rootFolder->getUserFolder($uid)->getFirstNodeById($fileId);
		if (!$node instanceof File || ($node->getPermissions() & Constants::PERMISSION_READ) === 0) {
			return null;
		}
		return $node;
	}

	/**
	 * Falso quando o arquivo chegou por um compartilhamento com download desligado ("somente
	 * visualização"): o WebDAV já recusa o download nesse caso, e esta rota não pode contorná-lo.
	 */
	public function canDownload(File $node): bool {
		$storage = $node->getStorage();
		if (!$storage->instanceOfStorage(ISharedStorage::class)) {
			return true;
		}
		// o storage do arquivo costuma vir embrulhado (lixeira, versões…): `instanceof` falharia
		// e o bloqueio nunca valeria, então se desembrulha até o storage do compartilhamento
		$shared = $storage instanceof ISharedStorage
			? $storage
			: (method_exists($storage, 'getInstanceOfStorage') ? $storage->getInstanceOfStorage(ISharedStorage::class) : null);
		if (!$shared instanceof ISharedStorage) {
			// não deveria acontecer; na dúvida, nega (é uma trava de segurança)
			return false;
		}
		return $shared->getShare()->getAttributes()?->getAttribute('permissions', 'download') !== false;
	}

	/**
	 * O fragment em cache para o estado atual do arquivo: o do próprio usuário, se houver, senão o
	 * compartilhado.
	 *
	 * @return ?array{file: ISimpleFile, source: string}
	 */
	public function find(string $uid, File $node): ?array {
		$folder = $this->root(false);
		if ($folder === null) {
			return null;
		}
		foreach ([self::SOURCE_USER => $this->userScope($uid), self::SOURCE_SHARED => self::SCOPE_SHARED] as $source => $scope) {
			$base = $this->entryName($scope, $node);
			// o `.json` é gravado por último: sem ele o `.frag` ainda pode estar sendo escrito
			try {
				if ($folder->fileExists($base . '.json') && $folder->fileExists($base . '.frag')) {
					return ['file' => $folder->getFile($base . '.frag'), 'source' => $source];
				}
			} catch (NotFoundException) {
				// apagado entre a checagem e a leitura (outra gravação ou a limpeza): sem cache
			}
		}
		return null;
	}

	/**
	 * Grava o fragment gerado pelo navegador, lendo de um fluxo (nunca carrega tudo em memória).
	 *
	 * @param resource $stream corpo da requisição
	 * @return string `shared` ou `user`: onde ficou
	 * @throws ProjectException `INVALID` etag inválido ou corpo vazio, `CONFLICT` etag desatualizado,
	 *                          `TOO_LARGE` corpo maior que o limite
	 */
	public function store(string $uid, File $node, string $etag, $stream): string {
		if (!self::validEtag($etag)) {
			throw new ProjectException('invalid etag', ProjectException::INVALID);
		}
		if ($etag !== $node->getEtag()) {
			throw new ProjectException('stale etag', ProjectException::CONFLICT);
		}
		$shared = $this->canWriteShared($uid, $node);
		$folder = $this->root(true);
		self::assertFolder($folder);
		$scope = $shared ? self::SCOPE_SHARED : $this->userScope($uid);
		$base = $this->entryName($scope, $node);
		$this->dropOtherVersions($folder, $scope, $node->getId(), $base);

		// O corpo vai primeiro para um buffer temporário (php://temp, que passa para disco acima de
		// 2 MB): o limite é conferido antes de qualquer escrita no cache e o arquivo final só
		// aparece completo, então quem lê nunca vê um `.frag` pela metade.
		$max = $this->maxBytes();
		// o compartilhado tem um teto global; o de cada usuário, a cota por usuário
		$used = $this->scopeBytes($folder, $scope, $node->getId());
		$scopeMax = $shared ? $this->sharedMaxBytes() : $this->userMaxBytes();
		$buffer = fopen('php://temp', 'w+b');
		if ($buffer === false) {
			throw new ProjectException('no buffer', ProjectException::FAILED);
		}
		try {
			$size = 0;
			while (!feof($stream)) {
				$chunk = fread($stream, 1 << 20);
				if ($chunk === false || $chunk === '') {
					break;
				}
				$size += strlen($chunk);
				if ($size > $max || $used + $size > $scopeMax) {
					throw new ProjectException('too large', ProjectException::TOO_LARGE);
				}
				fwrite($buffer, $chunk);
			}
			if ($size < 16) {
				throw new ProjectException('empty body', ProjectException::INVALID);
			}
			rewind($buffer);
			// sem o `.json` a entrada some para os leitores enquanto o `.frag` é regravado
			if ($folder->fileExists($base . '.json')) {
				$folder->getFile($base . '.json')->delete();
			}
			$this->replace($folder, $base . '.frag', $buffer);
		} finally {
			// o Nextcloud fecha o fluxo depois de gravá-lo; se não chegou a gravar, fecha-se aqui
			/** @psalm-suppress RedundantCondition */
			if (is_resource($buffer)) {
				fclose($buffer);
			}
		}
		$this->replace($folder, $base . '.json', json_encode(['uid' => $uid, 'at' => time(), 'size' => $size], JSON_THROW_ON_ERROR));
		if ($shared) {
			// o cache compartilhado é visto por outros: quem o alimentou fica na trilha da obra
			$ctx = $this->context->resolve($uid, $node->getId());
			$this->audit->log($ctx['project']['id'] ?? null, $uid, 'fragments.shared_stored', 'file', (string)$node->getId(), ['etag' => $etag, 'size' => $size]);
		}
		return $shared ? self::SOURCE_SHARED : self::SOURCE_USER;
	}

	/**
	 * Quem pode alimentar o cache compartilhado: só arquivos **dentro de uma obra** (um IFC pessoal
	 * não tem leitores além do dono, e deixar qualquer um gravar no cache de todos seria um canal
	 * para encher o disco), e nelas quem tem UPDATE no arquivo de origem ou papel `admin` ou `lead`.
	 */
	public function canWriteShared(string $uid, File $node): bool {
		$ctx = $this->context->resolve($uid, $node->getId());
		if ($ctx === null || !$ctx['inProject']) {
			return false;
		}
		return ($node->getPermissions() & Constants::PERMISSION_UPDATE) !== 0
			|| array_intersect(['admin', 'lead'], $ctx['roles']) !== [];
	}

	/**
	 * Apaga entradas cuja origem sumiu ou mudou (etag diferente). Chamado pelo job semanal.
	 *
	 * @return int quantidade de arquivos apagados
	 */
	public function purgeStale(): int {
		$folder = $this->root(false);
		if ($folder === null) {
			return 0;
		}
		$removed = 0;
		foreach ($folder->getDirectoryListing() as $file) {
			if (!preg_match('/^(?:s|u[0-9a-f]{32})-(\d+)-([A-Za-z0-9]+-\d+-\d+)\.(?:frag|json)$/', $file->getName(), $m)) {
				// resto de uma gravação interrompida ou de versão antiga do app
				$stale = str_ends_with($file->getName(), '.part');
			} else {
				$current = $this->rootFolder->getById((int)$m[1])[0] ?? null;
				// arquivo na lixeira ou nas versões (`/uid/files_trashbin/...`) ou outra versão: o cache não vale mais
				$stale = !$current instanceof File
					|| in_array(explode('/', $current->getPath())[2] ?? '', ['files_trashbin', 'files_versions'], true)
					|| self::versionToken($current) !== $m[2];
			}
			if ($stale) {
				try {
					$file->delete();
					$removed++;
				} catch (Throwable $e) {
					$this->logger->warning('bimcde: não foi possível apagar o fragment antigo', ['exception' => $e]);
				}
			}
		}
		return $removed;
	}

	/**
	 * Identifica a versão do arquivo: além do etag, o tamanho e o mtime. O Nextcloud só troca o etag
	 * de um arquivo quando o mtime muda, então duas gravações no mesmo segundo manteriam o etag e
	 * serviriam um fragment velho.
	 */
	private static function versionToken(File $node): string {
		return $node->getEtag() . '-' . $node->getSize() . '-' . $node->getMTime();
	}

	private function sharedMaxBytes(): int {
		$mb = $this->config->getValueInt(Application::APP_ID, 'fragments_shared_max_mb', self::DEFAULT_SHARED_MAX_MB);
		return max(1, $mb) * 1024 * 1024;
	}

	private function userMaxBytes(): int {
		$mb = $this->config->getValueInt(Application::APP_ID, 'fragments_user_max_mb', self::DEFAULT_USER_MAX_MB);
		return max(1, $mb) * 1024 * 1024;
	}

	/** Bytes que o escopo já guarda, sem contar as entradas do arquivo que está sendo regravado. */
	private function scopeBytes(ISimpleFolder $folder, string $scope, int $fileId): int {
		$total = 0;
		foreach ($folder->getDirectoryListing() as $file) {
			$name = $file->getName();
			if (str_starts_with($name, $scope . '-') && !str_starts_with($name, $scope . '-' . $fileId . '-') && str_ends_with($name, '.frag')) {
				$total += (int)$file->getSize();
			}
		}
		return $total;
	}

	private function entryName(string $scope, File $node): string {
		return $scope . '-' . $node->getId() . '-' . self::versionToken($node);
	}

	/** O uid não entra no nome: o hash evita caracteres especiais e nomes enormes. */
	private function userScope(string $uid): string {
		return 'u' . substr(hash('sha256', $uid), 0, 32);
	}

	private function maxBytes(): int {
		$mb = $this->config->getValueInt(Application::APP_ID, 'fragments_max_mb', self::DEFAULT_MAX_MB);
		return max(1, $mb) * 1024 * 1024;
	}

	/** Apaga o cache de versões antigas do mesmo arquivo (mesmo `fileId`, outro etag). */
	private function dropOtherVersions(ISimpleFolder $folder, string $scope, int $fileId, string $keep): void {
		foreach ($folder->getDirectoryListing() as $file) {
			$name = $file->getName();
			if (str_starts_with($name, $scope . '-' . $fileId . '-') && !str_starts_with($name, $keep . '.')) {
				try {
					$file->delete();
				} catch (Throwable) {
				}
			}
		}
	}

	/**
	 * Grava (substituindo, se existir) um arquivo do cache.
	 *
	 * @param string|resource $content
	 */
	private function replace(ISimpleFolder $folder, string $name, $content): void {
		if ($folder->fileExists($name)) {
			$folder->getFile($name)->delete();
		}
		$folder->newFile($name, $content);
	}

	private static function assertFolder(?ISimpleFolder $folder): void {
		if ($folder === null) {
			throw new ProjectException('cache unavailable', ProjectException::FAILED);
		}
	}

	private function root(bool $create): ?ISimpleFolder {
		try {
			return $this->appData->getFolder(self::ROOT);
		} catch (NotFoundException) {
			return $create ? $this->appData->newFolder(self::ROOT) : null;
		}
	}
}
