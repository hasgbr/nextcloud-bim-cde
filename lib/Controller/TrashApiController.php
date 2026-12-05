<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\ResponseDefinitions;
use OCA\BimCde\Service\ProjectTrashService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * "Lixeira da obra" (etapa 1.10): lista e pede a restauração do que foi excluído do WIP.
 *
 * Só administrador da obra e líder de equipe (esta, só da própria equipe); quem não pode e obra
 * inexistente recebem a mesma resposta (403). Ver {@see ProjectTrashService}.
 *
 * @psalm-import-type BimCdeError from ResponseDefinitions
 * @psalm-import-type BimCdeTrashPage from ResponseDefinitions
 */
class TrashApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private readonly ProjectTrashService $trash,
		private readonly ProjectMapper $projects,
		private readonly IUserSession $session,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Itens excluídos do WIP que o usuário pode restaurar
	 *
	 * @param int $id Id da obra
	 * @param ?string $team Código da equipe (filtro)
	 * @param int $limit Itens por página (até 200)
	 * @param int $offset Posição inicial
	 * @return DataResponse<Http::STATUS_OK, BimCdeTrashPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Itens da lixeira
	 * 400: Obra sem lixeira (legada)
	 * 403: Obra inexistente ou sem acesso
	 * 404: Não encontrado
	 * 409: Conflito com o estado atual
	 * 429: Muitas requisições
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}/trash')]
	public function index(int $id, ?string $team = null, int $limit = 50, int $offset = 0): DataResponse {
		return $this->guard(function () use ($id, $team, $limit, $offset): DataResponse {
			return new DataResponse($this->trash->listFor($this->project($id), $this->uid(), $team, $limit, $offset), Http::STATUS_OK);
		});
	}

	/**
	 * Pede a restauração de um item (feita em segundo plano pelo cron)
	 *
	 * @param int $id Id da obra
	 * @param string $trashName Nome do item na lixeira
	 * @param int $fileId Id do arquivo
	 * @return DataResponse<Http::STATUS_ACCEPTED, array{queued: bool}, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 202: Restauração agendada
	 * 400: Obra sem lixeira (legada)
	 * 403: Obra inexistente ou sem acesso
	 * 404: Item não encontrado
	 * 409: Obra encerrada
	 * 429: Muitas requisições
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 20, period: 60)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/projects/{id}/trash')]
	public function restore(int $id, string $trashName, int $fileId): DataResponse {
		return $this->guard(function () use ($id, $trashName, $fileId): DataResponse {
			$this->trash->requestRestore($this->project($id), $this->uid(), $trashName, $fileId);
			return new DataResponse(['queued' => true], Http::STATUS_ACCEPTED);
		});
	}

	/** @throws AccessDeniedException */
	private function project(int $id): \OCA\BimCde\Db\Project {
		try {
			return $this->projects->find($id);
		} catch (DoesNotExistException $e) {
			throw new AccessDeniedException('Project not found', 0, $e);
		}
	}

	private function uid(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			throw new AccessDeniedException('Not logged in');
		}
		return $user->getUID();
	}

	/**
	 * @template S of Http::STATUS_*
	 * @template T
	 * @param callable(): DataResponse<S, T, array{}> $action
	 * @return DataResponse<S, T, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 */
	private function guard(callable $action): DataResponse {
		try {
			return $action();
		} catch (AccessDeniedException) {
			return new DataResponse(['message' => $this->l->t('You do not have access to this project or action.')], Http::STATUS_FORBIDDEN, []);
		} catch (ProjectException $e) {
			return new DataResponse(['message' => $e->getMessage()], match ($e->getKind()) {
				ProjectException::INVALID => Http::STATUS_BAD_REQUEST,
				ProjectException::NOT_FOUND => Http::STATUS_NOT_FOUND,
				ProjectException::CONFLICT => Http::STATUS_CONFLICT,
				default => Http::STATUS_INTERNAL_SERVER_ERROR,
			}, []);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro na API da lixeira', ['app' => Application::APP_ID, 'exception' => $e]);
			return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR, []);
		}
	}
}
