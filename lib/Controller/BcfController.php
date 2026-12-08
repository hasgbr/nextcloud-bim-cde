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
use OCA\BimCde\Service\Bcf\BcfAccess;
use OCA\BimCde\Service\Bcf\BcfExportService;
use OCA\BimCde\Service\Bcf\BcfImportService;
use OCA\BimCde\Service\Bcf\CommentService;
use OCA\BimCde\Service\Bcf\TopicService;
use OCA\BimCde\Service\Bcf\ViewpointService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\FrontpageRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\OpenAPI;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\StreamResponse;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Apontamentos no formato da BCF-API 3.0 (etapa 3.2). **Não é API pública** (D5): serve só à
 * interface do app, com a sessão do Nextcloud e o token CSRF; não há `PublicPage` nem CORS, e `NoCSRFRequired` só na
 * leitura da imagem do ponto de vista (o `<img>` do navegador não envia o token). O prefixo `/bcf/3.0/projects/{projectCode}` imita o da BCF-API só para que as respostas
 * tenham o mesmo formato (e possam ser validadas contra os JSON Schemas oficiais).
 *
 * Obra inexistente, obra sem participação do usuário e leitor dão a mesma resposta (403). Um GUID de
 * outra obra dá 404. Os dados vão sempre para os serviços, que decidem o que cada papel pode.
 */
#[OpenAPI(scope: OpenAPI::SCOPE_IGNORE)]
class BcfController extends Controller {
	private const MAX_BODY = 6_000_000;

	public function __construct(
		IRequest $request,
		private readonly IUserSession $userSession,
		private readonly ProjectMapper $projects,
		private readonly TopicService $topics,
		private readonly CommentService $comments,
		private readonly ViewpointService $viewpoints,
		private readonly BcfAccess $access,
		private readonly BcfExportService $exporter,
		private readonly BcfImportService $importer,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/** Listas permitidas da obra (tipos, status, prioridades, rótulos, etapas). */
	#[NoAdminRequired]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/extensions')]
	public function extensions(string $projectCode): Response {
		return $this->run($projectCode, function (Project $p, string $uid): array {
			$this->access->policy($p, $uid);
			return $this->access->extensions($p);
		});
	}

	/** Troca as listas da obra (só o administrador da obra). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/bcf/3.0/projects/{projectCode}/extensions')]
	public function saveExtensions(string $projectCode): Response {
		return $this->run($projectCode, function (Project $p, string $uid): array {
			$this->access->policy($p, $uid);
			if (!in_array(\OCA\BimCde\Model\Role::Admin, $this->access->roles($p, $uid), true)) {
				throw new AccessDeniedException('Only the project admin can change the lists');
			}
			return $this->access->saveExtensions($p, $this->body(), $uid);
		});
	}

	/** Lista de apontamentos, com `$filter`, `$orderby`, `$top` e `$skip` (subconjunto OData). */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics')]
	public function listTopics(string $projectCode): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->list($p, $uid, [
			'filter' => $this->param('$filter'),
			'orderby' => $this->param('$orderby'),
			'top' => $this->param('$top'),
			'skip' => $this->param('$skip'),
		], $this->flag('includeAuthorization')));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/bcf/3.0/projects/{projectCode}/topics')]
	public function createTopic(string $projectCode): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->create($p, $uid, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}')]
	public function getTopic(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->get($p, $uid, $topicGuid, $this->flag('includeAuthorization')));
	}

	/** Altera os campos enviados; quem só é responsável pode mudar apenas o status. */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}')]
	public function updateTopic(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->update($p, $uid, $topicGuid, $this->body()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 30, period: 60)]
	#[FrontpageRoute(verb: 'DELETE', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}')]
	public function deleteTopic(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, function (Project $p, string $uid) use ($topicGuid): array {
			$this->topics->delete($p, $uid, $topicGuid);
			return [];
		}, Http::STATUS_NO_CONTENT);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/events')]
	public function events(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->events($p, $uid, $topicGuid));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/files')]
	public function setFiles(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->setFiles($p, $uid, $topicGuid, $this->body()['files'] ?? $this->body()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/document_references')]
	public function setDocumentReferences(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->setDocumentReferences($p, $uid, $topicGuid, $this->body()['document_references'] ?? $this->body()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/related_topics')]
	public function setRelatedTopics(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->topics->setRelated($p, $uid, $topicGuid, $this->body()['related_topics'] ?? $this->body()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/comments')]
	public function listComments(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->comments->list($p, $uid, $topicGuid, $this->flag('includeAuthorization')));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/comments')]
	public function createComment(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->comments->create($p, $uid, $topicGuid, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 60)]
	#[FrontpageRoute(verb: 'PUT', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/comments/{commentGuid}')]
	public function updateComment(string $projectCode, string $topicGuid, string $commentGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->comments->update($p, $uid, $topicGuid, $commentGuid, $this->body()));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'DELETE', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/comments/{commentGuid}')]
	public function deleteComment(string $projectCode, string $topicGuid, string $commentGuid): Response {
		return $this->run($projectCode, function (Project $p, string $uid) use ($topicGuid, $commentGuid): array {
			$this->comments->delete($p, $uid, $topicGuid, $commentGuid);
			return [];
		}, Http::STATUS_NO_CONTENT);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/viewpoints')]
	public function listViewpoints(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->viewpoints->list($p, $uid, $topicGuid));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/viewpoints')]
	public function createViewpoint(string $projectCode, string $topicGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->viewpoints->create($p, $uid, $topicGuid, $this->body()), Http::STATUS_CREATED);
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 240, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/viewpoints/{viewpointGuid}')]
	public function getViewpoint(string $projectCode, string $topicGuid, string $viewpointGuid): Response {
		return $this->run($projectCode, fn (Project $p, string $uid): array => $this->viewpoints->get($p, $uid, $topicGuid, $viewpointGuid));
	}

	#[NoAdminRequired]
	#[UserRateLimit(limit: 60, period: 60)]
	#[FrontpageRoute(verb: 'DELETE', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/viewpoints/{viewpointGuid}')]
	public function deleteViewpoint(string $projectCode, string $topicGuid, string $viewpointGuid): Response {
		return $this->run($projectCode, function (Project $p, string $uid) use ($topicGuid, $viewpointGuid): array {
			$this->viewpoints->delete($p, $uid, $topicGuid, $viewpointGuid);
			return [];
		}, Http::STATUS_NO_CONTENT);
	}

	/**
	 * A imagem do ponto de vista (PNG ou JPEG). Sem exigir o token CSRF: é uma leitura, e o `<img>`
	 * do navegador não consegue enviá-lo. A sessão e o papel na obra continuam exigidos.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UserRateLimit(limit: 240, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/3.0/projects/{projectCode}/topics/{topicGuid}/viewpoints/{viewpointGuid}/snapshot')]
	public function snapshot(string $projectCode, string $topicGuid, string $viewpointGuid): Response {
		$result = $this->run($projectCode, fn (Project $p, string $uid): array => $this->viewpoints->snapshot($p, $uid, $topicGuid, $viewpointGuid));
		if (!$result instanceof DataResponse || $result->getStatus() !== Http::STATUS_OK) {
			return $result;
		}
		[$bytes, $mime] = $result->getData();
		$response = new DataDisplayResponse($bytes, Http::STATUS_OK, ['Content-Type' => $mime]);
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		$response->addHeader('Content-Security-Policy', "default-src 'none'; sandbox");
		$response->addHeader('Cache-Control', 'private, no-cache');
		return $response;
	}

	/**
	 * Exporta os apontamentos (os do `$filter`, ou todos) como `.bcfzip`, versão `3.0` (padrão) ou `2.1`.
	 * É GET e só lê, mas o download sai pelo cliente do app (com o token), não por link.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 10, period: 60)]
	#[FrontpageRoute(verb: 'GET', url: '/bcf/export/{projectCode}')]
	public function export(string $projectCode): Response {
		$result = $this->run($projectCode, fn (Project $p, string $uid): array => $this->exporter->export($p, $uid, $this->param('version') ?? '3.0', $this->param('$filter')));
		if (!$result instanceof DataResponse || $result->getStatus() !== Http::STATUS_OK) {
			return $result;
		}
		$file = $result->getData();
		$response = new StreamResponse($file['path']);
		$response->addHeader('Content-Type', 'application/zip');
		$response->addHeader('Content-Disposition', 'attachment; filename="' . $file['name'] . '"');
		$response->addHeader('X-Content-Type-Options', 'nosniff');
		$response->addHeader('Cache-Control', 'private, no-store');
		return $response;
	}

	/**
	 * Importa um `.bcfzip` (campo `file`) com a política `skip`, `overwrite` ou `duplicate` para
	 * apontamentos que já existem. Devolve o relatório da importação.
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 5, period: 60)]
	#[FrontpageRoute(verb: 'POST', url: '/bcf/import/{projectCode}')]
	public function import(string $projectCode): Response {
		return $this->run($projectCode, function (Project $p, string $uid): array {
			// a autorização vem antes de olhar o que foi enviado: quem não participa recebe 403 mesmo sem arquivo
			$this->access->policy($p, $uid);
			$upload = $this->request->getUploadedFile('file');
			$tmp = is_array($upload) && is_string($upload['tmp_name'] ?? null) ? $upload['tmp_name'] : '';
			$error = is_array($upload) ? (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
			if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
				throw new ProjectException($this->l->t('The file is too large to import.'), ProjectException::TOO_LARGE);
			}
			if ($error !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
				throw new ProjectException($this->l->t('Choose a .bcfzip file to import.'), ProjectException::INVALID);
			}
			return $this->importer->import($p, $uid, $tmp, $this->param('policy') ?? 'skip');
		});
	}

	/**
	 * Resolve a obra, roda a ação e traduz as exceções para HTTP. A ação recebe a obra e o uid.
	 *
	 * @param callable(Project, string): array<mixed> $action
	 */
	private function run(string $projectCode, callable $action, int $success = Http::STATUS_OK): Response {
		try {
			$uid = $this->userSession->getUser()?->getUID();
			$project = null;
			if (preg_match('/^[A-Za-z0-9-]{1,32}$/', $projectCode) === 1) {
				try {
					$project = $this->projects->findByCode(strtoupper($projectCode));
				} catch (DoesNotExistException) {
				}
			}
			if ($uid === null || $project === null) {
				return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('You do not have access to this project or action.'));
			}
			$data = $action($project, $uid);
			return new DataResponse($success === Http::STATUS_NO_CONTENT ? null : $data, $success);
		} catch (AccessDeniedException) {
			return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('You do not have access to this project or action.'));
		} catch (ProjectException $e) {
			return $this->error(match ($e->getKind()) {
				ProjectException::INVALID => Http::STATUS_BAD_REQUEST,
				ProjectException::NOT_FOUND => Http::STATUS_NOT_FOUND,
				ProjectException::CONFLICT => Http::STATUS_CONFLICT,
				ProjectException::TOO_LARGE => Http::STATUS_REQUEST_ENTITY_TOO_LARGE,
				default => Http::STATUS_INTERNAL_SERVER_ERROR,
			}, $e->getMessage());
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro na API de apontamentos', ['app' => Application::APP_ID, 'exception' => $e]);
			return $this->error(Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('Unexpected error. See the server log.'));
		}
	}

	/**
	 * Corpo JSON como lista associativa (as chaves da rota ficam de fora).
	 *
	 * O limite real de tamanho é o do servidor (`post_max_size` e o limite do Apache/nginx): quando
	 * o controller roda o framework já leu o corpo. A conferência de `Content-Length` é só uma
	 * segunda barreira (documentado em `docs/admin-guide`).
	 *
	 * @return array<mixed>
	 */
	private function body(): array {
		if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > self::MAX_BODY) {
			throw new ProjectException($this->l->t('The request is too large.'), ProjectException::TOO_LARGE);
		}
		$params = $this->request->getParams();
		foreach (['projectCode', 'topicGuid', 'commentGuid', 'viewpointGuid', '_route', 'requesttoken'] as $reserved) {
			unset($params[$reserved]);
		}
		return $params;
	}

	private function param(string $name): ?string {
		$v = $this->request->getParam($name);
		return is_string($v) ? $v : null;
	}

	private function flag(string $name): bool {
		return filter_var($this->request->getParam($name, 'false'), FILTER_VALIDATE_BOOLEAN);
	}

	private function error(int $status, string $message): DataResponse {
		return new DataResponse(['message' => $message], $status);
	}
}
