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
use OCA\BimCde\Service\PackageService;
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
 * Decisão B: pacotes de entrega, autorização e aceitação (etapa 5.5).
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF. A autorização fina (papel por fase,
 * equipe) está no `PackageService`; aqui só se exige participação na obra. Quem não participa recebe 403,
 * igual a uma obra inexistente.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class PackageController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly PackageService $packages,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Pacotes visíveis ao usuário e os contêineres que ele pode pôr num novo pacote. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/packages')]
	public function index(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse([
				'items' => $this->packages->presentMany($p, $this->packages->list($p, $uid), $uid),
				'candidates' => $this->packages->candidates($p, $uid),
			]);
		});
	}

	/**
	 * Cria um pacote em rascunho.
	 *
	 * @param string $title título do pacote
	 * @param string $milestone marco (opcional)
	 * @param list<int> $containerIds contêineres compartilhados
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/packages')]
	public function create(int $id, string $title = '', string $milestone = '', array $containerIds = []): DataResponse {
		return $this->guard(function () use ($id, $title, $milestone, $containerIds): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			$pkg = $this->packages->create($p, $uid, $title, $milestone, $containerIds);
			return new DataResponse($this->packages->present($p, $pkg, $uid), Http::STATUS_CREATED);
		});
	}

	/** Um pacote. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/packages/{packageId}', requirements: ['packageId' => '\d+'])]
	public function show(int $id, int $packageId): DataResponse {
		return $this->guard(function () use ($id, $packageId): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->packages->present($p, $this->packages->get($p, $uid, $packageId), $uid));
		});
	}

	/**
	 * Troca o título, o marco e os contêineres de um rascunho.
	 *
	 * @param list<int> $containerIds
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/packages/{packageId}', requirements: ['packageId' => '\d+'])]
	public function update(int $id, int $packageId, string $title = '', string $milestone = '', array $containerIds = []): DataResponse {
		return $this->guard(function () use ($id, $packageId, $title, $milestone, $containerIds): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			$pkg = $this->packages->update($p, $uid, $packageId, $title, $milestone, $containerIds);
			return new DataResponse($this->packages->present($p, $pkg, $uid));
		});
	}

	/** Exclui um rascunho. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'DELETE', url: '/api/v1/projects/{id}/packages/{packageId}', requirements: ['packageId' => '\d+'])]
	public function destroy(int $id, int $packageId): DataResponse {
		return $this->guard(function () use ($id, $packageId): DataResponse {
			$this->packages->delete($this->memberProject($id), $this->uid(), $packageId);
			return new DataResponse([]);
		});
	}

	/** Envia o pacote (congela os itens). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/packages/{packageId}/submit', requirements: ['packageId' => '\d+'])]
	public function submit(int $id, int $packageId): DataResponse {
		return $this->guard(function () use ($id, $packageId): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->packages->present($p, $this->packages->submit($p, $uid, $packageId), $uid));
		});
	}

	/** Autoriza o pacote inteiro (parte fornecedora líder). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/packages/{packageId}/authorize', requirements: ['packageId' => '\d+'])]
	public function authorize(int $id, int $packageId, string $comment = ''): DataResponse {
		return $this->guard(function () use ($id, $packageId, $comment): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->packages->present($p, $this->packages->authorize($p, $uid, $packageId, $comment), $uid));
		});
	}

	/** Rejeita o pacote inteiro; o motivo é obrigatório. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/packages/{packageId}/reject', requirements: ['packageId' => '\d+'])]
	public function reject(int $id, int $packageId, string $reason = ''): DataResponse {
		return $this->guard(function () use ($id, $packageId, $reason): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->packages->present($p, $this->packages->reject($p, $uid, $packageId, $reason), $uid));
		});
	}

	/** Aceita o pacote inteiro (parte requerente): publica os itens. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/packages/{packageId}/accept', requirements: ['packageId' => '\d+'])]
	public function accept(int $id, int $packageId, string $comment = ''): DataResponse {
		return $this->guard(function () use ($id, $packageId, $comment): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->packages->present($p, $this->packages->accept($p, $uid, $packageId, $comment), $uid));
		});
	}

	/**
	 * O relatório do pacote em PDF (transmittal).
	 *
	 * @return DataDownloadResponse<Http::STATUS_OK, string, array<string, mixed>>|DataResponse<Http::STATUS_*, mixed, array<never, never>>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/packages/{packageId}/transmittal', requirements: ['packageId' => '\d+'])]
	public function transmittal(int $id, int $packageId): DataDownloadResponse|DataResponse {
		try {
			$this->access->clearCache();
			$p = $this->memberProject($id);
			$pdf = $this->packages->transmittal($p, $this->uid(), $packageId);
			$response = new DataDownloadResponse($pdf['content'], $pdf['name'], 'application/pdf');
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			return $response;
		} catch (Throwable $e) {
			return $this->error($e);
		}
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
		$this->logger->error('bimcde: erro na API de pacotes', ['app' => Application::APP_ID, 'exception' => $e]);
		return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
