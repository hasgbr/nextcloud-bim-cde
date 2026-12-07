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
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\IntegrityProblemText;
use OCA\BimCde\Service\IntegrityStore;
use OCA\BimCde\Service\ProjectAccessService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\DataResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Resultado da última verificação de integridade da obra (etapa 5.11, R-02/R-09). Só leitura e só do
 * administrador da obra: quem roda a verificação é o job diário ou `occ bimcde:integrity:verify`.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class IntegrityController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly IntegrityStore $store,
		private readonly IntegrityProblemText $texts,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** `checked: false` se nunca foi verificada. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/integrity')]
	public function show(int $id): DataResponse {
		try {
			$this->access->clearCache();
			$user = $this->session->getUser();
			if ($user === null) {
				throw new AccessDeniedException('Not logged in');
			}
			$this->access->assertRole($user->getUID(), $id, Role::Admin);
			try {
				$this->projects->find($id);
			} catch (DoesNotExistException $e) {
				throw new AccessDeniedException('Project not found', 0, $e);
			}
			$r = $this->store->get($id);
			if ($r === null) {
				return new DataResponse(['checked' => false]);
			}
			return new DataResponse([
				'checked' => true,
				'at' => $r['at'],
				'full' => $r['full'],
				'ok' => $r['ok'],
				'files' => $r['files'],
				'hashed' => $r['hashed'],
				'deferred' => $r['deferred'],
				'incomplete' => $r['incomplete'],
				'problemCount' => $r['problemCount'],
				'problems' => array_map(fn (array $p): array => ['code' => $p['code'], 'message' => $this->texts->describe($p)], $r['problems']),
			]);
		} catch (AccessDeniedException $e) {
			return new DataResponse(['message' => $this->l->t('You do not have access to this project or action.')], Http::STATUS_FORBIDDEN);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro na API de integridade', ['app' => Application::APP_ID, 'exception' => $e]);
			return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
