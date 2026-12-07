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
use OCA\BimCde\Service\DeliverableService;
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
 * Plano de entregas da obra (etapa 5.8): lista com situação e indicadores, cadastro, exportação e importação
 * de CSV/XLSX.
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF. Quem vê e quem edita o quê está em
 * `DeliverableService`; aqui só se exige participação na obra.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class DeliverableController extends Controller {
	/** Tamanho máximo do corpo da importação (o XLSX vai em base64, ~4/3 do arquivo). */
	private const MAX_IMPORT_BYTES = 6 * 1024 * 1024;

	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly DeliverableService $deliverables,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** O plano visível ao usuário, com situação, indicadores e permissões. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/deliverables')]
	public function index(int $id): DataResponse {
		return $this->guard(fn (): DataResponse => new DataResponse($this->deliverables->plan($this->memberProject($id), $this->uid())));
	}

	/**
	 * Cria um entregável.
	 *
	 * @param string $containerId ID do contêiner previsto (nome do arquivo sem extensão)
	 * @param string $title título
	 * @param int $teamId equipe
	 * @param string $milestone marco (opcional)
	 * @param string $dueDate data prevista `AAAA-MM-DD` (opcional)
	 * @param string $responsible responsável (opcional)
	 * @param string $targetState `shared` ou `published`
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/deliverables')]
	public function create(int $id, string $containerId = '', string $title = '', int $teamId = 0, string $milestone = '', string $dueDate = '', string $responsible = '', string $targetState = 'shared'): DataResponse {
		return $this->guard(function () use ($id, $containerId, $title, $teamId, $milestone, $dueDate, $responsible, $targetState): DataResponse {
			$d = $this->deliverables->create($this->memberProject($id), $this->uid(), compact('containerId', 'title', 'teamId', 'milestone', 'dueDate', 'responsible', 'targetState'));
			return new DataResponse($d, Http::STATUS_CREATED);
		});
	}

	/** Altera um entregável (os mesmos campos da criação). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/deliverables/{deliverableId}', requirements: ['deliverableId' => '\d+'])]
	public function update(int $id, int $deliverableId, string $containerId = '', string $title = '', int $teamId = 0, string $milestone = '', string $dueDate = '', string $responsible = '', string $targetState = 'shared'): DataResponse {
		return $this->guard(function () use ($id, $deliverableId, $containerId, $title, $teamId, $milestone, $dueDate, $responsible, $targetState): DataResponse {
			$d = $this->deliverables->update($this->memberProject($id), $this->uid(), $deliverableId, compact('containerId', 'title', 'teamId', 'milestone', 'dueDate', 'responsible', 'targetState'));
			return new DataResponse($d);
		});
	}

	/** Remove um entregável. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 3600)]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/v1/projects/{id}/deliverables/{deliverableId}', requirements: ['deliverableId' => '\d+'])]
	public function destroy(int $id, int $deliverableId): DataResponse {
		return $this->guard(function () use ($id, $deliverableId): DataResponse {
			$this->deliverables->delete($this->memberProject($id), $this->uid(), $deliverableId);
			return new DataResponse(['deleted' => true]);
		});
	}

	/**
	 * Exporta o plano em CSV ou XLSX (MIDP; com `team`, o TIDP daquela equipe).
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @param string $team código da equipe (opcional)
	 * @return DataDownloadResponse<Http::STATUS_OK, string, array<string, mixed>>|DataResponse<Http::STATUS_*, mixed, array<never, never>>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/deliverables/export')]
	public function export(int $id, string $format = 'csv', string $team = ''): DataDownloadResponse|DataResponse {
		try {
			$this->access->clearCache();
			$file = $this->deliverables->export($this->memberProject($id), $this->uid(), $format, $team);
			$response = new DataDownloadResponse($file['content'], $file['filename'], $file['mime']);
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			return $response;
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/**
	 * Importa um CSV ou XLSX. Com `dryRun` (padrão) só mostra o que mudaria.
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @param string $content o texto do CSV, ou o XLSX em base64
	 * @param bool $dryRun simular sem gravar
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/deliverables/import')]
	public function import(int $id, string $format = 'csv', string $content = '', bool $dryRun = true): DataResponse {
		return $this->guard(function () use ($id, $format, $content, $dryRun): DataResponse {
			$p = $this->memberProject($id);
			if (strlen($content) > self::MAX_IMPORT_BYTES) {
				throw new ProjectException($this->l->t('The file is too large (4 MB at most).'), ProjectException::TOO_LARGE);
			}
			if ($format === 'xlsx') {
				$content = base64_decode($content, true);
				if ($content === false) {
					throw new ProjectException($this->l->t('The file could not be read. Send a CSV or XLSX file exported from the plan.'), ProjectException::INVALID);
				}
			}
			return new DataResponse($this->deliverables->import($p, $this->uid(), $format, $content, $dryRun));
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
		$this->logger->error('bimcde: erro na API do plano de entregas', ['app' => Application::APP_ID, 'exception' => $e]);
		return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
