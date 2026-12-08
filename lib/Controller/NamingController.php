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
use OCA\BimCde\Service\ClassificationService;
use OCA\BimCde\Service\NamingService;
use OCA\BimCde\Service\ProjectAccessService;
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
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Convenção de nomenclatura e tabela de classificação da obra (etapa 5.2).
 *
 * Serve só à própria interface (D5): sessão do Nextcloud e token CSRF. Ler a convenção, validar um nome e
 * procurar na classificação: qualquer participante da obra; gravar a convenção e importar a classificação:
 * papel `admin` na obra. Quem não participa recebe 403, igual a uma obra inexistente.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class NamingController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly NamingService $naming,
		private readonly ClassificationService $classification,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** A convenção em vigor, se é própria da obra e quantos itens há na classificação. */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/naming')]
	public function show(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->memberProject($id);
			return new DataResponse([
				'convention' => $this->naming->convention($p)->toArray(),
				'custom' => $this->naming->isCustom($p),
				'classification_count' => $this->classification->count($id),
			]);
		});
	}

	/**
	 * Grava a convenção (administrador da obra).
	 *
	 * @param string $delimiter `-` ou `_`
	 * @param array<mixed> $fields campos, na ordem do nome
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/naming')]
	public function save(int $id, string $delimiter = '-', array $fields = []): DataResponse {
		return $this->guard(function () use ($id, $delimiter, $fields): DataResponse {
			$p = $this->adminProject($id);
			$c = $this->naming->save($p, ['delimiter' => $delimiter, 'fields' => $fields], $this->uid());
			return new DataResponse(['convention' => $c->toArray(), 'custom' => true]);
		});
	}

	/** Confere um nome de arquivo (a mensagem sai no idioma de quem pergunta). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/projects/{id}/naming/validate')]
	public function validate(int $id, string $filename = ''): DataResponse {
		return $this->guard(function () use ($id, $filename): DataResponse {
			$p = $this->memberProject($id);
			if (mb_strlen($filename) > 255) {
				throw new ProjectException($this->l->t('The file name is too long.'), ProjectException::INVALID);
			}
			return new DataResponse($this->naming->validate($p, $filename, $this->l10nFactory->findLanguage(Application::APP_ID)));
		});
	}

	/** Procura na classificação (código ou descrição). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/classifications')]
	public function classifications(int $id, string $q = '', int $limit = ClassificationService::SEARCH_MAX): DataResponse {
		return $this->guard(function () use ($id, $q, $limit): DataResponse {
			$this->memberProject($id);
			return new DataResponse(['items' => $this->classification->search($id, $q, $limit), 'total' => $this->classification->count($id)]);
		});
	}

	/**
	 * Substitui a tabela de classificação por um CSV `codigo;descricao` (administrador da obra).
	 *
	 * @param string $csv conteúdo do arquivo, UTF-8
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/projects/{id}/classifications')]
	public function importClassifications(int $id, string $csv = ''): DataResponse {
		return $this->guard(function () use ($id, $csv): DataResponse {
			$p = $this->adminProject($id);
			return new DataResponse($this->classification->import($p, $csv, $this->uid()));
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

	/** @throws AccessDeniedException */
	private function adminProject(int $id): Project {
		$p = $this->memberProject($id);
		$this->access->assertRole($this->uid(), $id, Role::Admin);
		return $p;
	}

	/**
	 * @param callable(): DataResponse<Http::STATUS_*, mixed, array<never, never>> $action
	 * @return DataResponse<Http::STATUS_*, mixed, array<never, never>>
	 */
	private function guard(callable $action): DataResponse {
		try {
			$this->access->clearCache();
			return $action();
		} catch (AccessDeniedException) {
			return new DataResponse(['message' => $this->l->t('You do not have access to this project or action.')], Http::STATUS_FORBIDDEN);
		} catch (ProjectException $e) {
			return new DataResponse(['message' => $e->getMessage()], match ($e->getKind()) {
				ProjectException::INVALID => Http::STATUS_BAD_REQUEST,
				ProjectException::NOT_FOUND => Http::STATUS_NOT_FOUND,
				ProjectException::CONFLICT => Http::STATUS_CONFLICT,
				ProjectException::TOO_LARGE => Http::STATUS_REQUEST_ENTITY_TOO_LARGE,
				default => Http::STATUS_INTERNAL_SERVER_ERROR,
			});
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro na API de nomenclatura', ['app' => Application::APP_ID, 'exception' => $e]);
			return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
