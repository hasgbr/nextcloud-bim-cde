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
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\ContainerHistoryService;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ReviewChecklistService;
use OCA\BimCde\Service\ReviewService;
use OCA\BimCde\Service\SuitabilityService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Decisão A: enviar para revisão, aprovar, rejeitar e cancelar (etapa 5.3).
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF. A autorização fina (equipe,
 * líder, autoaprovação) está no `ReviewService`; aqui só se exige participação na obra. Quem não
 * participa recebe 403, igual a uma obra inexistente.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class ReviewController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly ReviewService $reviews,
		private readonly SuitabilityService $suitability,
		private readonly ReviewChecklistService $checklist,
		private readonly ContainerHistoryService $history,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Pedidos de revisão visíveis ao usuário.
	 *
	 * @param string $status `open` (em andamento) ou `all`
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/reviews')]
	public function index(int $id, string $status = 'open'): DataResponse {
		return $this->guard(function () use ($id, $status): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			$list = $this->reviews->list($p, $uid, $status === 'all' ? null : ['freezing', 'pending', 'approving']);
			return new DataResponse([
				'items' => array_map(fn ($r) => $this->reviews->present($p, $r, $uid), $list),
				'allow_self_approval' => $this->reviews->allowSelfApproval($p),
			]);
		});
	}

	/**
	 * Envia um arquivo do WIP para revisão.
	 *
	 * @param int $fileId arquivo no WIP da equipe do usuário
	 * @param string $suitability_code adequação (obrigatória)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/reviews')]
	public function submit(int $id, int $fileId = 0, string $suitability_code = '', string $title = '', string $classification_code = '', string $description = ''): DataResponse {
		return $this->guard(function () use ($id, $fileId, $suitability_code, $title, $classification_code, $description): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			$r = $this->reviews->submit($p, $uid, $fileId, [
				'suitability_code' => $suitability_code,
				'title' => $title,
				'classification_code' => $classification_code,
				'description' => $description,
			]);
			return new DataResponse($this->reviews->present($p, $r, $uid), Http::STATUS_CREATED);
		});
	}

	/** Códigos de adequação que se aplicam ao estado Compartilhado, no idioma de quem lê. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/suitability')]
	public function suitability(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$this->memberProject($id);
			$all = $this->suitability->forProject($id, $this->l10nFactory->findLanguage(Application::APP_ID));
			return new DataResponse(['items' => array_values(array_filter($all, static fn (array $c) => $c['state'] === 'shared'))]);
		});
	}

	/** Um pedido. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/reviews/{reviewId}')]
	public function show(int $id, int $reviewId): DataResponse {
		return $this->guard(function () use ($id, $reviewId): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->reviews->present($p, $this->reviews->get($p, $uid, $reviewId), $uid));
		});
	}

	/**
	 * Aprova para compartilhamento (líder da equipe).
	 *
	 * @param list<mixed> $checked chaves dos critérios do checklist que o líder confirmou
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/reviews/{reviewId}/approve')]
	public function approve(int $id, int $reviewId, string $comment = '', array $checked = []): DataResponse {
		return $this->guard(function () use ($id, $reviewId, $comment, $checked): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->reviews->present($p, $this->reviews->approve($p, $uid, $reviewId, $comment, $checked), $uid));
		});
	}

	/**
	 * Rejeita, com o motivo e as alterações requeridas.
	 *
	 * @param list<string> $changes alterações requeridas (opcional)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/reviews/{reviewId}/reject')]
	public function reject(int $id, int $reviewId, string $reason = '', array $changes = []): DataResponse {
		return $this->guard(function () use ($id, $reviewId, $reason, $changes): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->reviews->present($p, $this->reviews->reject($p, $uid, $reviewId, $reason, $changes), $uid));
		});
	}

	/** Cancela o pedido (quem enviou ou o líder da equipe). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/reviews/{reviewId}/cancel')]
	public function cancel(int $id, int $reviewId): DataResponse {
		return $this->guard(function () use ($id, $reviewId): DataResponse {
			$p = $this->memberProject($id);
			$uid = $this->uid();
			return new DataResponse($this->reviews->present($p, $this->reviews->cancel($p, $uid, $reviewId), $uid));
		});
	}

	/**
	 * O arquivo congelado, só para a equipe dona (nunca por share).
	 *
	 * @return StreamResponse<Http::STATUS_OK, array<string, mixed>>|DataResponse<Http::STATUS_*, mixed, array<never, never>>
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/reviews/{reviewId}/content')]
	public function content(int $id, int $reviewId): StreamResponse|DataResponse {
		try {
			$this->access->clearCache();
			$p = $this->memberProject($id);
			$file = $this->reviews->content($p, $this->uid(), $reviewId);
			$stream = $file->fopen('r');
			if (!is_resource($stream)) {
				throw new ProjectException($this->l->t('Review request not found.'), ProjectException::NOT_FOUND);
			}
			$response = new StreamResponse($stream);
			$response->addHeader('Content-Type', $file->getMimeType());
			$response->addHeader('Content-Length', (string)$file->getSize());
			$response->addHeader('Content-Disposition', 'attachment; filename*=UTF-8\'\'' . rawurlencode($file->getName()));
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			return $response;
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/** Devolve ao WIP um contêiner compartilhado (líder da equipe). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/containers/{containerId}/withdraw')]
	public function withdraw(int $id, int $containerId): DataResponse {
		return $this->guard(function () use ($id, $containerId): DataResponse {
			$p = $this->memberProject($id);
			return new DataResponse($this->reviews->presentContainer($this->reviews->withdraw($p, $this->uid(), $containerId)));
		});
	}

	/** Contêineres da obra, com o código de revisão no idioma de quem lê. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/containers')]
	public function containers(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->memberProject($id);
			return new DataResponse(['items' => $this->reviews->containersOf($p, $this->uid())]);
		});
	}

	/** Um contêiner com os metadados e o histórico de decisões. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/containers/{containerId}')]
	public function container(int $id, int $containerId): DataResponse {
		return $this->guard(function () use ($id, $containerId): DataResponse {
			$p = $this->memberProject($id);
			$out = $this->history->forContainerId($p, $this->uid(), $containerId, $this->l10nFactory->findLanguage(Application::APP_ID));
			return $out === null
				? new DataResponse(['message' => $this->l->t('Container not found.')], Http::STATUS_NOT_FOUND)
				: new DataResponse($out);
		});
	}

	/**
	 * O contêiner de um arquivo (o ID é o nome sem a extensão), com o histórico: alimenta a aba CDE do Files.
	 * `container` é nulo se o arquivo ainda não foi enviado para revisão; 404 se o usuário não o enxerga.
	 */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/files/{fileId}/container')]
	public function fileContainer(int $fileId): DataResponse {
		return $this->guard(function () use ($fileId): DataResponse {
			$out = $this->history->forFile($this->uid(), $fileId, $this->l10nFactory->findLanguage(Application::APP_ID));
			return $out === null
				? new DataResponse(['message' => $this->l->t('File not found.')], Http::STATUS_NOT_FOUND)
				: new DataResponse($out);
		});
	}

	/**
	 * Liga ou desliga a autoaprovação da obra (administrador).
	 *
	 * @param bool $allow_self_approval se quem enviou pode aprovar o próprio envio
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/workflow')]
	public function workflow(int $id, bool $allow_self_approval = false): DataResponse {
		return $this->guard(function () use ($id, $allow_self_approval): DataResponse {
			$p = $this->memberProject($id);
			$this->access->assertRole($this->uid(), $id, Role::Admin);
			$this->reviews->setSelfApproval($p, $allow_self_approval, $this->uid());
			return new DataResponse(['allow_self_approval' => $allow_self_approval]);
		});
	}

	/** O checklist de revisão da obra (critérios, esquemas IFC aceitos) com os rótulos no idioma de quem lê. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/review-checklist')]
	public function checklist(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->memberProject($id);
			return new DataResponse($this->checklist->present($p));
		});
	}

	/**
	 * Grava o checklist de revisão (administrador da obra).
	 *
	 * @param list<mixed> $ifc_schemas famílias de esquema IFC aceitas (vazio = qualquer)
	 * @param list<mixed> $items critérios: `key`, `category`, `required`, `enabled` e `text` (só dos próprios)
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/review-checklist')]
	public function saveChecklist(int $id, array $ifc_schemas = [], array $items = []): DataResponse {
		return $this->guard(function () use ($id, $ifc_schemas, $items): DataResponse {
			$p = $this->memberProject($id);
			$this->access->assertRole($this->uid(), $id, Role::Admin);
			$this->checklist->save($p, ['ifc_schemas' => $ifc_schemas, 'items' => $items], $this->uid());
			return new DataResponse($this->checklist->present($p));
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
		$this->logger->error('bimcde: erro na API de revisão', ['app' => Application::APP_ID, 'exception' => $e]);
		return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
