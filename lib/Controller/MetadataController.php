<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\MetadataExchangeService;
use OCA\BimCde\Service\ProjectAccessService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Troca de metadados por planilha (etapa 5.9): registro de documentos em CSV/XLSX e importação de metadados
 * (só o administrador da obra), com simulação antes de aplicar.
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF. Quem vê o quê e quem importa está em
 * `MetadataExchangeService`; aqui só se exige participação na obra.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class MetadataController extends Controller {
	/** Tamanho máximo do corpo da importação (o XLSX vai em base64, ~4/3 do arquivo). */
	private const MAX_IMPORT_BYTES = 6 * 1024 * 1024;

	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly MetadataExchangeService $metadata,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Exporta o registro de documentos que o usuário vê.
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @return DataDownloadResponse<Http::STATUS_OK, string, array<string, mixed>>|DataResponse<Http::STATUS_*, mixed, array<never, never>>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/metadata/export')]
	public function export(int $id, string $format = 'csv'): DataDownloadResponse|DataResponse {
		try {
			$this->access->clearCache();
			$file = $this->metadata->export($this->memberProject($id), $this->uid(), $format);
			$response = new DataDownloadResponse($file['content'], $file['filename'], $file['mime']);
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			return $response;
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/**
	 * Importa metadados de um CSV ou XLSX. Com `dryRun` (padrão) só mostra o que mudaria.
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @param string $content o texto do CSV, ou o XLSX em base64
	 * @param bool $dryRun simular sem gravar
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/metadata/import')]
	public function import(int $id, string $format = 'csv', string $content = '', bool $dryRun = true): DataResponse {
		return $this->guard(function () use ($id, $format, $content, $dryRun): DataResponse {
			$p = $this->memberProject($id);
			if (strlen($content) > self::MAX_IMPORT_BYTES) {
				throw new ProjectException($this->l->t('The file is too large (4 MB at most).'), ProjectException::TOO_LARGE);
			}
			if ($format === 'xlsx') {
				$content = base64_decode($content, true);
				if ($content === false) {
					throw new ProjectException($this->l->t('The file could not be read. Send a CSV or XLSX file exported from the register.'), ProjectException::INVALID);
				}
			}
			return new DataResponse($this->metadata->import($p, $this->uid(), $format, $content, $dryRun));
		});
	}

	private function uid(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			throw new AccessDeniedException('Not logged in');
		}
		return $user->getUID();
	}

	/** @throws AccessDeniedException também se a obra não existe (mesma resposta) */
	private function memberProject(int $id): Project {
		$this->access->assertMember($this->uid(), $id);
		try {
			return $this->projects->find($id);
		} catch (DoesNotExistException $e) {
			throw new AccessDeniedException('Project not found', 0, $e);
		}
	}

	/**
	 * @param callable(): DataResponse<Http::STATUS_*, mixed, array<never, never>> $action
	 * @return DataResponse<Http::STATUS_*, mixed, array<never, never>>
	 */
	private function guard(callable $action): DataResponse {
		try {
			$this->access->clearCache();
			return $action();
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** @return DataResponse<Http::STATUS_*, mixed, array<never, never>> */
	private function error(Throwable $e): DataResponse {
		if ($e instanceof AccessDeniedException) {
			return new DataResponse(['message' => $this->l->t('You do not have access to this project or action.')], Http::STATUS_FORBIDDEN);
		}
		if ($e instanceof ProjectException) {
			return new DataResponse(['message' => $e->getMessage()], match ($e->getKind()) {
				ProjectException::INVALID => Http::STATUS_BAD_REQUEST,
				ProjectException::NOT_FOUND => Http::STATUS_NOT_FOUND,
				ProjectException::CONFLICT => Http::STATUS_CONFLICT,
				ProjectException::FORBIDDEN => Http::STATUS_FORBIDDEN,
				ProjectException::TOO_LARGE => Http::STATUS_REQUEST_ENTITY_TOO_LARGE,
				default => Http::STATUS_INTERNAL_SERVER_ERROR,
			});
		}
		$this->logger->error('bimcde: erro na API de troca de metadados', ['app' => Application::APP_ID, 'exception' => $e]);
		return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
