<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Audit\AuditChainVerifier;
use OCA\BimCde\Audit\AuditExport;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\AuditProblemText;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ParticipationReportService;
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
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Integridade da trilha de auditoria e relatório de participação (etapa 5.10, ISO-16).
 *
 * Serve só à própria interface (D5): sessão e token CSRF. Tudo aqui é do **administrador da obra**.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class AuditController extends Controller {
	public function __construct(
		IRequest $request,
		private readonly IUserSession $session,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly MemberMapper $members,
		private readonly AuditChainVerifier $verifier,
		private readonly AuditExport $export,
		private readonly AuditService $audit,
		private readonly AuditProblemText $texts,
		private readonly ParticipationReportService $reports,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Confere a cadeia de selos da trilha da obra. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/audit/verify')]
	public function verify(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->adminProject($id);
			$r = $this->verifier->verify($p->getId());
			$chain = $r['chains'][0] ?? ['entries' => 0, 'head' => null, 'problems' => [], 'problemCount' => 0];
			return new DataResponse([
				'ok' => $r['ok'],
				'entries' => $chain['entries'],
				'unsealed' => $r['unsealed'],
				'strays' => $r['strays'],
				'head' => $chain['head'],
				'problemCount' => $chain['problemCount'],
				'problems' => array_map(fn (array $x): array => ['seq' => $x['seq'], 'code' => $x['code'], 'message' => $this->texts->problem($x['code'], $x['seq'])], $chain['problems']),
			]);
		});
	}

	/** Baixa a trilha da obra, assinada (JSON). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/audit/export')]
	public function export(int $id): DataDownloadResponse|DataResponse {
		try {
			$this->access->clearCache();
			$p = $this->adminProject($id);
			$uid = $this->uid();
			$doc = $this->export->build($p, $uid, $this->time->getTime());
			$this->audit->log($p->getId(), $uid, 'audit.exported', 'project', (string)$p->getId(), ['records' => $doc['count'], 'via' => 'api']);
			$name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $p->getCode() . '-audit-trail') ?? 'audit-trail';
			$response = new DataDownloadResponse(json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), $name . '.json', 'application/json');
			$response->addHeader('X-Content-Type-Options', 'nosniff');
			return $response;
		} catch (Throwable $e) {
			return $this->error($e);
		}
	}

	/**
	 * Relatório do que um membro fez, acessou e recebeu na obra, da auditoria.
	 *
	 * @param string $format `json` ou `csv`
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 3600)]
	#[FrontpageRoute(verb: 'GET', url: '/api/v1/projects/{id}/members/{memberId}/report', requirements: ['memberId' => '\d+'])]
	public function memberReport(int $id, int $memberId, string $format = 'json'): DataDownloadResponse|DataResponse {
		try {
			$this->access->clearCache();
			$p = $this->adminProject($id);
			if (!in_array($format, ['json', 'csv'], true)) {
				throw new ProjectException($this->l->t('Unknown file format.'), ProjectException::INVALID);
			}
			try {
				$m = $this->members->find($memberId);
			} catch (DoesNotExistException $e) {
				throw new ProjectException($this->l->t('Participation not found.'), ProjectException::NOT_FOUND, $e);
			}
			if ($m->getProjectId() !== $p->getId()) {
				throw new ProjectException($this->l->t('Participation not found.'), ProjectException::NOT_FOUND);
			}
			$report = $this->reports->build($m, $this->time->getTime());
			$this->audit->log($p->getId(), $this->uid(), 'member.report_exported', 'member', (string)$m->getId(), ['format' => $format]);
			if ($format === 'json') {
				return new DataResponse($report);
			}
			$name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $p->getCode() . '-participation-' . $m->getPrincipalId()) ?? 'participation';
			$response = new DataDownloadResponse($this->reports->csv($report), $name . '.csv', 'text/csv; charset=utf-8');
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

	/** @throws AccessDeniedException se não é administrador da obra (ou a obra não existe: mesma resposta) */
	private function adminProject(int $id): Project {
		$this->access->assertRole($this->uid(), $id, Role::Admin);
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
		$this->logger->error('bimcde: erro na API de auditoria', ['app' => Application::APP_ID, 'exception' => $e]);
		return new DataResponse(['message' => $this->l->t('Unexpected error. See the server log.')], Http::STATUS_INTERNAL_SERVER_ERROR);
	}
}
