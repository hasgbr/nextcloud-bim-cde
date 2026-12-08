<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\FragmentCacheService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Conteúdo de arquivos e cache de fragments para o visualizador (etapa 2.2).
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF (o cliente envia o
 * `requesttoken`), sem `NoCSRFRequired`. Fora do OCS porque as respostas são binárias. O `fileId`
 * é resolvido na home do usuário; quem não enxerga o item recebe 404, igual a um inexistente.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class FragmentController extends Controller {
	/** Tipos que o visualizador abre (extensão em minúsculas → tipo servido). */
	private const CONTENT_TYPES = [
		'ifc' => 'application/octet-stream',
		'pdf' => 'application/pdf',
		'png' => 'image/png',
		'jpg' => 'image/jpeg',
		'jpeg' => 'image/jpeg',
	];

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly FragmentCacheService $cache,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Conteúdo de um arquivo IFC, PDF ou imagem
	 *
	 * 200: o arquivo (binário); 404: inexistente ou invisível; 415: tipo que o visualizador não abre
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/files/{fileId}/content')]
	public function content(int $fileId): Response {
		$uid = $this->userSession->getUser()?->getUID();
		$node = $uid === null ? null : $this->cache->visibleFile($uid, $fileId);
		if ($node === null) {
			return $this->error(Http::STATUS_NOT_FOUND, $this->l->t('File not found.'));
		}
		if (!$this->cache->canDownload($node)) {
			return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('The owner of this share does not allow downloading the file.'));
		}
		$type = self::CONTENT_TYPES[strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION))] ?? null;
		if ($type === null) {
			return $this->error(Http::STATUS_UNSUPPORTED_MEDIA_TYPE, $this->l->t('The viewer cannot open this type of file.'));
		}
		$stream = $node->fopen('rb');
		if ($stream === false) {
			return $this->error(Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('Unexpected error. See the server log.'));
		}
		$response = new StreamResponse($stream);
		$response->addHeader('Content-Type', $type);
		$response->addHeader('Content-Length', (string)$node->getSize());
		$response->addHeader('ETag', '"' . $node->getEtag() . '"');
		$response->addHeader('X-Bimcde-Etag', $node->getEtag());
		$response->addHeader('Content-Disposition', 'attachment; filename="file"');
		$response->addHeader('Cache-Control', 'private, no-cache');
		return $response;
	}

	/**
	 * Fragments em cache para a versão atual de um IFC
	 *
	 * 200: o `.frag` (binário), com `X-Bimcde-Fragments-Source` (`shared` ou `user`);
	 * 404: sem cache para a versão atual, ou arquivo inexistente ou invisível
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/files/{fileId}/fragments')]
	public function fragments(int $fileId): Response {
		$uid = $this->userSession->getUser()?->getUID();
		$node = $uid === null ? null : $this->cache->visibleFile($uid, $fileId);
		if ($uid === null || $node === null || !FragmentCacheService::supports($node->getName())) {
			return $this->error(Http::STATUS_NOT_FOUND, $this->l->t('File not found.'));
		}
		if (!$this->cache->canDownload($node)) {
			return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('The owner of this share does not allow downloading the file.'));
		}
		$hit = $this->cache->find($uid, $node);
		if ($hit === null) {
			return $this->error(Http::STATUS_NOT_FOUND, $this->l->t('No cached fragments for this version of the file.'));
		}
		$response = new StreamResponse($hit['file']->read());
		$response->addHeader('Content-Type', 'application/octet-stream');
		$response->addHeader('Content-Length', (string)$hit['file']->getSize());
		$response->addHeader('Content-Disposition', 'attachment; filename="file.frag"');
		$response->addHeader('X-Bimcde-Fragments-Source', $hit['source']);
		$response->addHeader('X-Bimcde-Etag', $node->getEtag());
		$response->addHeader('Cache-Control', 'private, no-cache');
		return $response;
	}

	/**
	 * Guarda os fragments que o navegador gerou para a versão atual de um IFC
	 *
	 * O corpo da requisição é o `.frag` (binário). Quem pode alterar o arquivo ou é `admin` ou `lead`
	 * da obra alimenta o cache compartilhado; os demais, só o próprio cache.
	 *
	 * 201: guardado (`source`: `shared` ou `user`); 400: etag ou corpo inválido; 404: arquivo
	 * inexistente ou invisível; 409: o etag não é mais o do arquivo; 413: corpo acima do limite (por entrada ou o total do usuário)
	 *
	 * @param string $etag etag do arquivo de origem, como veio no cabeçalho `X-Bimcde-Etag`
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/files/{fileId}/fragments')]
	public function store(int $fileId, string $etag = ''): DataResponse {
		$uid = $this->userSession->getUser()?->getUID();
		$node = $uid === null ? null : $this->cache->visibleFile($uid, $fileId);
		if ($uid === null || $node === null || !FragmentCacheService::supports($node->getName())) {
			return $this->error(Http::STATUS_NOT_FOUND, $this->l->t('File not found.'));
		}
		if (!$this->cache->canDownload($node)) {
			return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('The owner of this share does not allow downloading the file.'));
		}
		$body = fopen('php://input', 'rb');
		if ($body === false) {
			return $this->error(Http::STATUS_BAD_REQUEST, $this->l->t('Invalid request body.'));
		}
		try {
			$source = $this->cache->store($uid, $node, $etag, $body);
			return new DataResponse(['source' => $source], Http::STATUS_CREATED);
		} catch (ProjectException $e) {
			return match ($e->getKind()) {
				ProjectException::CONFLICT => $this->error(Http::STATUS_CONFLICT, $this->l->t('The file changed since it was read. Reload it.')),
				ProjectException::TOO_LARGE => $this->error(Http::STATUS_REQUEST_ENTITY_TOO_LARGE, $this->l->t('The fragments are larger than the configured limit.')),
				ProjectException::INVALID => $this->error(Http::STATUS_BAD_REQUEST, $this->l->t('Invalid request body.')),
				default => $this->unexpected($e),
			};
		} catch (Throwable $e) {
			return $this->unexpected($e);
		} finally {
			fclose($body);
		}
	}

	private function unexpected(Throwable $e): DataResponse {
		$this->logger->error('bimcde: erro no cache de fragments', ['app' => Application::APP_ID, 'exception' => $e]);
		return $this->error(Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('Unexpected error. See the server log.'));
	}

	private function error(int $status, string $message): DataResponse {
		return new DataResponse(['message' => $message], $status);
	}
}
