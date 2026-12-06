<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\ResponseDefinitions;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ProjectModelsService;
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
 * Modelos IFC de uma obra que o usuário pode abrir juntos no visualizador (federação, etapa 2.3).
 *
 * Serve só à interface do app (D5): sessão + `OCS-APIRequest`. Obra inexistente e obra de que o
 * usuário não participa dão a mesma resposta (403), como no restante da API de obras. Dentro da
 * obra, cada arquivo só entra na lista se o usuário o enxerga com leitura (ver `ProjectModelsService`).
 *
 * @psalm-import-type BimCdeError from ResponseDefinitions
 * @psalm-import-type BimCdeModelFile from ResponseDefinitions
 */
class ModelApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ProjectMapper $projects,
		private readonly ProjectAccessService $access,
		private readonly ProjectModelsService $models,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Modelos IFC da obra visíveis para o usuário
	 *
	 * @param string $project Código da obra (ex.: OBR1)
	 * @return DataResponse<Http::STATUS_OK, list<BimCdeModelFile>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Lista de modelos (áreas Compartilhado e Publicado e o Em andamento que o usuário vê)
	 * 400: Código de obra inválido
	 * 403: Obra inexistente ou sem participação do usuário
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[ApiRoute(verb: 'GET', url: '/api/v1/models')]
	public function index(string $project = ''): DataResponse {
		if (preg_match('/^[A-Za-z0-9-]{1,32}$/', $project) !== 1) {
			return new DataResponse(['message' => $this->l->t('Invalid project code.')], Http::STATUS_BAD_REQUEST);
		}
		try {
			$uid = $this->userSession->getUser()?->getUID();
			$entity = null;
			try {
				$entity = $this->projects->findByCode(strtoupper($project));
			} catch (DoesNotExistException) {
			}
			// obra inexistente faz a mesma consulta de participação (id 0), para o tempo não distinguir os casos
			if ($uid === null || !$this->access->isMember($uid, $entity?->getId() ?? 0) || $entity === null) {
				return new DataResponse(['message' => $this->l->t('You do not have access to this project or action.')], Http::STATUS_FORBIDDEN);
			}
			return new DataResponse($this->models->listFor($uid, $entity), Http::STATUS_OK);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro ao listar os modelos da obra', ['app' => Application::APP_ID, 'exception' => $e]);
			return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
