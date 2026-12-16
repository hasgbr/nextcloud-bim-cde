<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AppSetup;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\PasswordConfirmationRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Configuração inicial assistida (Administração › CDE BIM). **Só administradores do Nextcloud**: as
 * rotas não levam `NoAdminRequired`, então o framework recusa os demais antes de chegar aqui.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class SetupController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly AppSetup $setup,
		private readonly IUserSession $session,
		private readonly IGroupManager $groups,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[FrontpageRoute(verb: 'GET', url: '/api/v1/setup')]
	public function status(): DataResponse {
		return $this->run(fn () => $this->setup->status());
	}

	/** Cria (se não existir) e protege a conta de serviço. `adopt` protege uma conta que já existe. */
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/setup/service-account')]
	public function serviceAccount(bool $adopt = false): DataResponse {
		return $this->run(function () use ($adopt): array {
			$this->setup->provisionAccount($this->actor(), $adopt);
			return $this->setup->status();
		});
	}

	/**
	 * Plano B: a conta configurada é de outra pessoa; cria e protege uma conta com uid livre
	 * (`cde-bim`…) e passa a usá-la, sem tocar na existente.
	 */
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/setup/service-account/alternative')]
	public function alternativeAccount(): DataResponse {
		return $this->run(function (): array {
			$this->setup->provisionAlternative($this->actor());
			return $this->setup->status();
		});
	}

	/** Volta do plano B: usa (e protege) a conta que já existia, se nenhuma obra foi criada. */
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/setup/service-account/existing')]
	public function existingAccount(): DataResponse {
		return $this->run(function (): array {
			$this->setup->useExistingAccount($this->actor());
			return $this->setup->status();
		});
	}

	/** @param array<mixed> $groups ids de grupo (lista vazia: só administradores criam obras) */
	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'PUT', url: '/api/v1/setup/creators')]
	public function creators(array $groups = []): DataResponse {
		return $this->run(function () use ($groups): array {
			foreach ($groups as $group) {
				if (!is_string($group)) {
					throw new ProjectException($this->l->t('The list of groups must contain only group ids.'), ProjectException::INVALID);
				}
			}
			$this->setup->setCreators($groups, $this->actor());
			return $this->setup->status();
		});
	}

	#[PasswordConfirmationRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'POST', url: '/api/v1/setup/retention')]
	public function retention(): DataResponse {
		return $this->run(function (): array {
			$this->setup->applyRetention($this->actor());
			return $this->setup->status();
		});
	}

	/** Busca de grupos para o seletor (id e nome). */
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/setup/groups')]
	public function searchGroups(string $search = ''): DataResponse {
		return $this->run(function () use ($search): array {
			$out = [];
			foreach ($this->groups->search($search, 20) as $group) {
				$out[] = ['id' => $group->getGID(), 'name' => $group->getDisplayName()];
			}
			return ['groups' => $out];
		});
	}

	private function actor(): string {
		return $this->session->getUser()?->getUID() ?? 'system';
	}

	/** @param callable(): array<string, mixed> $fn */
	private function run(callable $fn): DataResponse {
		try {
			return new DataResponse($fn());
		} catch (ProjectException $e) {
			$code = match ($e->getCode()) {
				ProjectException::NOT_FOUND => Http::STATUS_NOT_FOUND,
				ProjectException::CONFLICT => Http::STATUS_CONFLICT,
				ProjectException::FAILED => Http::STATUS_INTERNAL_SERVER_ERROR,
				default => Http::STATUS_BAD_REQUEST,
			};
			return new DataResponse(['message' => $e->getMessage()], $code);
		} catch (Throwable $e) {
			$this->logger->error('bimcde: setup failed', ['exception' => $e]);
			return new DataResponse(['message' => $this->l->t('Unexpected error. See the Nextcloud log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
