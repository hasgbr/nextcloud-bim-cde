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
use OCA\BimCde\Service\ArchiveService;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ProjectClosureService;
use OCA\BimCde\Service\ReviewService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Arquivamento, retenção e encerramento da obra (etapa 5.6).
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF. A autorização fina (papel de
 * administrador, parte líder) está nos serviços; aqui só se exige participação na obra.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class ArchiveController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly ArchiveService $archive,
		private readonly ProjectClosureService $closure,
		private readonly ReviewService $reviews,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Arquiva um contêiner (administrador). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/containers/{containerId}/archive', requirements: ['containerId' => '\d+'])]
	public function archiveContainer(int $id, int $containerId, string $reason = ''): DataResponse {
		return $this->guard(function () use ($id, $containerId, $reason): DataResponse {
			$p = $this->memberProject($id);
			$c = $this->archive->archiveContainer($p, $this->uid(), $containerId, $reason);
			return new DataResponse($this->reviews->presentContainer($c));
		});
	}

	/** Prazo de retenção e situação dos contêineres arquivados (administrador e parte líder). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/retention')]
	public function retention(int $id): DataResponse {
		return $this->guard(fn (): DataResponse => new DataResponse($this->archive->retention($this->memberProject($id), $this->uid())));
	}

	/** Define o prazo de retenção, em anos (administrador). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/retention')]
	public function setRetention(int $id, int $years = 0): DataResponse {
		return $this->guard(function () use ($id, $years): DataResponse {
			$p = $this->archive->setRetention($this->memberProject($id), $this->uid(), $years);
			return new DataResponse($this->archive->retention($p, $this->uid()));
		});
	}

	/** O que impede o encerramento e a situação atual (administrador). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/closure')]
	public function closureStatus(int $id): DataResponse {
		return $this->guard(fn (): DataResponse => new DataResponse($this->closure->readiness($this->memberProject($id), $this->uid())));
	}

	/** Encerra a obra, ou conclui o que ficou pendente de um encerramento anterior (administrador). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/close')]
	public function close(int $id, string $reason = ''): DataResponse {
		return $this->guard(function () use ($id, $reason): DataResponse {
			$uid = $this->uid();
			$result = $this->closure->close($this->memberProject($id), $uid, $reason);
			return new DataResponse(['warnings' => $result['warnings'], 'complete' => $result['complete']] + $this->closure->readiness($result['project'], $uid));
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
				default => Http::STATUS_INTERNAL_SERVER_ERROR,
			});
		}
		$this->logger->error('bimcde: erro na API de arquivamento', ['app' => Application::APP_ID, 'exception' => $e]);
		return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
