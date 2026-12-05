<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\ResponseDefinitions;
use OCA\BimCde\Service\FileContextService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Contexto CDE de um arquivo (aba da barra lateral do Files, etapa 1.8).
 *
 * Serve só à interface do app (D5): sessão + `OCS-APIRequest`. O `fileId` é resolvido na home do
 * próprio usuário; quem não enxerga o item recebe 404, igual a um item que não existe.
 *
 * @psalm-import-type BimCdeError from ResponseDefinitions
 * @psalm-import-type BimCdeFileContext from ResponseDefinitions
 */
class FileApiController extends OCSController {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly FileContextService $context,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Contexto CDE de um arquivo ou pasta
	 *
	 * @param int $fileId Id do arquivo no Nextcloud
	 * @return DataResponse<Http::STATUS_OK, BimCdeFileContext, array{}>|DataResponse<Http::STATUS_NOT_FOUND|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Contexto (`inProject` é falso para itens fora de obras CDE)
	 * 404: Item inexistente ou invisível para o usuário
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/files/{fileId}/context')]
	public function context(int $fileId): DataResponse {
		try {
			$uid = $this->userSession->getUser()?->getUID();
			$result = $uid === null ? null : $this->context->resolve($uid, $fileId);
			if ($result === null) {
				return new DataResponse(['message' => $this->l->t('File not found.')], Http::STATUS_NOT_FOUND);
			}
			return new DataResponse($result, Http::STATUS_OK);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro no contexto do arquivo', ['app' => Application::APP_ID, 'exception' => $e]);
			return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
