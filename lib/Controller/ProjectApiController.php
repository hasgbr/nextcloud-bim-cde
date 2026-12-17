<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Controller;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Dto\Dto;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\ResponseDefinitions;
use OCA\BimCde\Service\AccessCheckService;
use OCA\BimCde\Service\AclService;
use OCA\BimCde\Service\AreaPermissionService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\PermissionMatrixService;
use OCA\BimCde\Service\ProjectAccessService;
use OCA\BimCde\Service\ProjectCreators;
use OCA\BimCde\Service\ProjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\ApiRoute;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\OCSController;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserManager;
use OCP\IUserSession;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * API interna de obras, equipes, participações, simulador de acesso e auditoria (etapa 1.5).
 *
 * Serve só à interface do app (D5): sessão do Nextcloud + `OCS-APIRequest` (proteção CSRF do
 * OCS); nenhuma rota pública, CORS ou token próprio.
 *
 * Autorização, sempre antes de qualquer leitura:
 * - obra inexistente e obra de que o usuário não participa dão a mesma resposta (403), para não
 *   revelar quais obras existem;
 * - ler a obra, equipes e participações: qualquer participante;
 * - alterar a obra, equipes e participações, ver a auditoria e simular o acesso de outra pessoa:
 *   papel `admin` na obra;
 * - criar obra: administrador do Nextcloud ou membro de um grupo da configuração
 *   `project_creators`; quem cria entra como `admin` da obra.
 *
 * Erros: `{message}` traduzido, com 400 (dados), 403, 404 (item dentro de uma obra acessível),
 * 409 (conflito) ou 500.
 *
 * @psalm-import-type BimCdeError from ResponseDefinitions
 * @psalm-import-type BimCdeProject from ResponseDefinitions
 * @psalm-import-type BimCdeTeam from ResponseDefinitions
 * @psalm-import-type BimCdeMember from ResponseDefinitions
 * @psalm-import-type BimCdeAccess from ResponseDefinitions
 * @psalm-import-type BimCdeAuditPage from ResponseDefinitions
 * @psalm-import-type BimCdePermissions from ResponseDefinitions
 */
class ProjectApiController extends OCSController {
	/** Configuração (lista de ids de grupos) de quem pode criar obras, além dos admins do NC. */
	public const CONFIG_CREATORS = ProjectCreators::CONFIG_KEY;
	private const AUDIT_MAX = 200;

	public function __construct(
		IRequest $request,
		private readonly ProjectService $projects,
		private readonly MemberService $memberService,
		private readonly AccessCheckService $accessCheck,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projectMapper,
		private readonly TeamMapper $teams,
		private readonly MemberMapper $members,
		private readonly AuditEntryMapper $auditEntries,
		private readonly IUserSession $session,
		private readonly IUserManager $users,
		private readonly IGroupManager $groups,
		private readonly ProjectCreators $creators,
		private readonly PermissionMatrixService $matrix,
		private readonly AreaPermissionService $areaPermissions,
		private readonly AclService $acl,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Obras de que o usuário participa
	 *
	 * @return DataResponse<Http::STATUS_OK, list<BimCdeProject>, array{}>
	 *
	 * 200: Obras do usuário
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects')]
	public function index(): DataResponse {
		$uid = $this->uid();
		$out = [];
		foreach ($this->projectMapper->findByIds($this->access->projectIdsOf($uid)) as $p) {
			$out[] = $this->projectDto($p, $uid);
		}
		usort($out, static fn (array $a, array $b) => strcmp($a['code'], $b['code']));
		return new DataResponse($out, Http::STATUS_OK);
	}

	/**
	 * Cria uma obra com a estrutura ISO; quem cria passa a ser administrador dela
	 *
	 * @param string $code Código da obra (2 a 16 letras maiúsculas, dígitos ou hífens)
	 * @param string $name Nome da obra
	 * @param string $template Template da estrutura
	 * @param ?string $description Descrição
	 * @return DataResponse<Http::STATUS_CREATED, BimCdeProject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 201: Obra criada
	 * 400: Dados inválidos
	 * 403: Sem permissão para criar obras
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Código ou pasta já existem
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/projects')]
	public function create(string $code, string $name, string $template = 'iso-ptbr', ?string $description = null): DataResponse {
		$uid = $this->uid();
		if (!$this->creators->canCreate($uid)) {
			return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('You are not allowed to create projects.'));
		}
		return $this->guard(function () use ($uid, $code, $name, $template, $description): DataResponse {
			$p = $this->projects->create($code, $name, $template, $uid, $description);
			$this->memberService->add($p->getId(), Member::PRINCIPAL_USER, $uid, Role::Admin, null, $uid);
			return new DataResponse($this->projectDto($p, $uid), Http::STATUS_CREATED);
		});
	}

	/**
	 * Uma obra
	 *
	 * @param int $id Id da obra
	 * @return DataResponse<Http::STATUS_OK, BimCdeProject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Obra
	 * 400: Dados inválidos
	 * 403: Obra inexistente ou sem acesso
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}')]
	public function show(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->memberProject($id);
			return new DataResponse($this->projectDto($p, $this->uid()), Http::STATUS_OK);
		});
	}

	/**
	 * Altera nome e descrição (administrador da obra). O código não muda
	 *
	 * @param int $id Id da obra
	 * @param ?string $name Novo nome
	 * @param ?string $description Nova descrição ('' apaga)
	 * @return DataResponse<Http::STATUS_OK, BimCdeProject, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Obra alterada
	 * 400: Dados inválidos
	 * 403: Sem permissão
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 300, period: 3600)]
	#[ApiRoute(verb: 'PATCH', url: '/api/v1/projects/{id}')]
	public function update(int $id, ?string $name = null, ?string $description = null): DataResponse {
		return $this->guard(function () use ($id, $name, $description): DataResponse {
			$this->adminProject($id);
			$p = $this->projects->update($id, $name, $description, $this->uid());
			return new DataResponse($this->projectDto($p, $this->uid()), Http::STATUS_OK);
		});
	}

	/**
	 * Participações da obra
	 *
	 * @param int $id Id da obra
	 * @param bool $all Incluir as encerradas (só administrador da obra)
	 * @return DataResponse<Http::STATUS_OK, list<BimCdeMember>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Participações
	 * 400: Dados inválidos
	 * 403: Obra inexistente ou sem acesso
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}/members')]
	public function members(int $id, bool $all = false): DataResponse {
		return $this->guard(function () use ($id, $all): DataResponse {
			if ($all) {
				$this->adminProject($id);
			} else {
				$this->memberProject($id);
			}
			$list = $all ? $this->members->findByProject($id) : $this->members->findActiveByProject($id);
			return new DataResponse(array_map(fn (Member $m) => Dto::member($m, $this->displayName($m)), $list));
		});
	}

	/**
	 * Adiciona uma participação (administrador da obra)
	 *
	 * @param int $id Id da obra
	 * @param string $principalType 'user' ou 'group'
	 * @param string $principalId Id do usuário ou do grupo
	 * @param string $role Papel (admin, appointing, lead, team_lead, team_member, reader)
	 * @param ?int $teamId Equipe (obrigatória para team_lead e team_member)
	 * @return DataResponse<Http::STATUS_CREATED, BimCdeMember, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 201: Participação adicionada
	 * 400: Dados inválidos
	 * 403: Sem permissão
	 * 404: Usuário, grupo ou equipe não encontrados
	 * 409: Participação já existe
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/projects/{id}/members')]
	public function addMember(int $id, string $principalType, string $principalId, string $role, ?int $teamId = null): DataResponse {
		return $this->guard(function () use ($id, $principalType, $principalId, $role, $teamId): DataResponse {
			$this->adminProject($id);
			$r = Role::tryFrom($role);
			if ($r === null) {
				throw new ProjectException($this->l->t('Invalid role "%1$s". Use one of: %2$s.', [$role, implode(', ', array_map(static fn (Role $x) => $x->value, Role::cases()))]), ProjectException::INVALID);
			}
			$m = $this->memberService->add($id, $principalType, $principalId, $r, $teamId, $this->uid());
			return new DataResponse(Dto::member($m, $this->displayName($m)), Http::STATUS_CREATED);
		});
	}

	/**
	 * Encerra uma participação (administrador da obra). O registro é mantido
	 *
	 * O motivo é obrigatório, e a última participação de administrador da obra não pode ser
	 * encerrada (é preciso adicionar outro administrador antes).
	 *
	 * @param int $id Id da obra
	 * @param int $memberId Id da participação
	 * @param ?string $reason Motivo (obrigatório)
	 * @return DataResponse<Http::STATUS_OK, BimCdeMember, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Participação encerrada
	 * 400: Sem motivo ou dados inválidos
	 * 403: Sem permissão
	 * 404: Participação não encontrada nesta obra
	 * 409: Já encerrada, ou é o último administrador da obra
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/projects/{id}/members/{memberId}')]
	public function endMember(int $id, int $memberId, ?string $reason = null): DataResponse {
		return $this->guard(function () use ($id, $memberId, $reason): DataResponse {
			$this->adminProject($id);
			try {
				$m = $this->members->find($memberId);
			} catch (DoesNotExistException $e) {
				throw new ProjectException($this->l->t('Participation not found.'), ProjectException::NOT_FOUND, $e);
			}
			if ($m->getProjectId() !== $id) {
				throw new ProjectException($this->l->t('Participation not found.'), ProjectException::NOT_FOUND);
			}
			$m = $this->memberService->end($memberId, $this->uid(), $reason);
			return new DataResponse(Dto::member($m, $this->displayName($m)), Http::STATUS_OK);
		});
	}

	/**
	 * Equipes da obra
	 *
	 * @param int $id Id da obra
	 * @return DataResponse<Http::STATUS_OK, list<BimCdeTeam>, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Equipes
	 * 400: Dados inválidos
	 * 403: Obra inexistente ou sem acesso
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}/teams')]
	public function teams(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$this->memberProject($id);
			return new DataResponse(array_map(Dto::team(...), $this->teams->findByProject($id)), Http::STATUS_OK);
		});
	}

	/**
	 * Cria uma equipe de tarefa (administrador da obra): pasta WIP, grupo e compartilhamento
	 *
	 * @param int $id Id da obra
	 * @param string $code Código da equipe (ex.: ELE)
	 * @param string $name Nome da equipe
	 * @param ?string $organization Organização (empresa)
	 * @return DataResponse<Http::STATUS_CREATED, BimCdeTeam, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 201: Equipe criada
	 * 400: Dados inválidos
	 * 403: Sem permissão
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Equipe já existe
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 120, period: 3600)]
	#[ApiRoute(verb: 'POST', url: '/api/v1/projects/{id}/teams')]
	public function addTeam(int $id, string $code, string $name, ?string $organization = null): DataResponse {
		return $this->guard(function () use ($id, $code, $name, $organization): DataResponse {
			$this->adminProject($id);
			$t = $this->projects->addTeam($id, $code, $name, $this->uid(), $organization);
			return new DataResponse(Dto::team($t), Http::STATUS_CREATED);
		});
	}

	/**
	 * Simulador: o que um usuário pode fazer num caminho da obra, e por quê
	 *
	 * Cada participante pode simular o próprio acesso; o de outra pessoa, só o administrador da obra.
	 * Para quem não administra a obra, `exists` e `isDir` só são verdadeiros se o próprio usuário
	 * enxerga o item (o simulador não revela o que há no WIP de outras equipes).
	 *
	 * @param int $id Id da obra
	 * @param string $path Caminho dentro da pasta da obra ('' = a pasta da obra)
	 * @param ?string $user Usuário a simular (padrão: quem pergunta)
	 * @return DataResponse<Http::STATUS_OK, BimCdeAccess, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Explicação do acesso
	 * 400: Caminho inválido
	 * 403: Sem permissão
	 * 404: Usuário não encontrado
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}/access')]
	public function access(int $id, string $path = '', ?string $user = null): DataResponse {
		return $this->guard(function () use ($id, $path, $user): DataResponse {
			$uid = $this->uid();
			$target = $user === null || $user === '' ? $uid : $user;
			$p = $target === $uid ? $this->memberProject($id) : $this->adminProject($id);
			$result = $this->accessCheck->explain($target, $p, $path);
			if ($result['user_path'] === null && !in_array(Role::Admin, $this->access->getRoles($uid, $id), true)) {
				// Quem não administra a obra não pode usar o simulador para descobrir se existe algo
				// que não enxerga (ex.: um arquivo no WIP de outra equipe; ISO-05).
				$result['exists'] = false;
				$result['is_dir'] = false;
			}
			return new DataResponse(Dto::access($result), Http::STATUS_OK);
		});
	}

	/**
	 * Trilha de auditoria da obra, da mais recente para a mais antiga (administrador da obra)
	 *
	 * @param int $id Id da obra
	 * @param int<1, 200> $limit Quantos registros
	 * @param int<0, max> $offset A partir de qual
	 * @return DataResponse<Http::STATUS_OK, BimCdeAuditPage, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Página da auditoria
	 * 400: Dados inválidos
	 * 403: Sem permissão
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}/audit')]
	public function audit(int $id, int $limit = 50, int $offset = 0): DataResponse {
		return $this->guard(function () use ($id, $limit, $offset): DataResponse {
			$this->adminProject($id);
			$limit = max(1, min(self::AUDIT_MAX, $limit));
			$offset = max(0, $offset);
			return new DataResponse([
				'total' => $this->auditEntries->countByProject($id),
				'entries' => array_map(Dto::audit(...), $this->auditEntries->findByProject($id, $limit, $offset)),
			], Http::STATUS_OK);
		});
	}

	/**
	 * Matriz de permissões da obra (ISO: papel × área; legada: máscara e regras)
	 *
	 * @param int $id Id da obra
	 * @return DataResponse<Http::STATUS_OK, BimCdePermissions, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Matriz de permissões
	 * 400: Dados inválidos
	 * 403: Obra inexistente ou sem acesso
	 * 404: Usuário, grupo, equipe ou participação não encontrados
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[ApiRoute(verb: 'GET', url: '/api/v1/projects/{id}/permissions')]
	public function permissions(int $id): DataResponse {
		return $this->guard(function () use ($id): DataResponse {
			$p = $this->memberProject($id);
			return new DataResponse($this->matrix->matrix($p), Http::STATUS_OK);
		});
	}

	/**
	 * Muda a permissão de um papel numa área (obra ISO; administrador da obra)
	 *
	 * Compartilhado, Publicado, Arquivado e o WIP das outras equipes exigem `confirmed=true`:
	 * mudar essas áreas contorna o fluxo ISO 19650 (ADR-011). A mudança fica na auditoria.
	 *
	 * @param int $id Id da obra
	 * @param string $role Papel (admin, appointing, lead, team_lead, team_member, reader)
	 * @param string $area Área (mgmt, shared, published, archived, reference, wip_other)
	 * @param string $level Nível (none, read, write)
	 * @param bool $confirmed Confirmação expressa (obrigatória nas áreas sensíveis)
	 * @return DataResponse<Http::STATUS_OK, BimCdePermissions, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Permissão gravada e aplicada; matriz atualizada
	 * 400: Papel, área ou nível inválidos; falta a confirmação; obra legada
	 * 403: Sem permissão
	 * 404: Não encontrado
	 * 409: Obra encerrada
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/projects/{id}/permissions')]
	public function setAreaPermission(int $id, string $role, string $area, string $level, bool $confirmed = false): DataResponse {
		return $this->guard(function () use ($id, $role, $area, $level, $confirmed): DataResponse {
			$p = $this->adminProject($id);
			$p = $this->areaPermissions->set($p, $role, $area, $level, $confirmed, $this->uid());
			return new DataResponse($this->matrix->matrix($p), Http::STATUS_OK);
		});
	}

	/**
	 * Cria ou substitui uma regra da máscara (obra legada; administrador da obra)
	 *
	 * @param int $id Id da obra
	 * @param string $subject team:<EQUIPE>, role:<papel> ou role:<papel>@team:<EQUIPE>
	 * @param string $path Pasta relativa à pasta da obra ('' ou '/' = a pasta da obra)
	 * @param string $permissions Letras r, w, c, d, ou read/work
	 * @return DataResponse<Http::STATUS_OK, BimCdePermissions, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Regra gravada; matriz atualizada
	 * 400: Sujeito, caminho ou permissões inválidos; obra ISO
	 * 403: Sem permissão
	 * 404: Equipe não encontrada
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[ApiRoute(verb: 'PUT', url: '/api/v1/projects/{id}/rules')]
	public function setRule(int $id, string $subject, string $path, string $permissions): DataResponse {
		return $this->guard(function () use ($id, $subject, $path, $permissions): DataResponse {
			$p = $this->adminProject($id);
			$this->acl->setRule($p, $subject, $path, $this->acl->parsePermissions($permissions), $this->uid());
			return new DataResponse($this->matrix->matrix($p), Http::STATUS_OK);
		});
	}

	/**
	 * Remove uma regra da máscara (obra legada; administrador da obra)
	 *
	 * @param int $id Id da obra
	 * @param string $subject Sujeito da regra
	 * @param string $path Pasta da regra
	 * @return DataResponse<Http::STATUS_OK, BimCdePermissions, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 *
	 * 200: Regra removida; matriz atualizada
	 * 400: Sujeito ou caminho inválidos; obra ISO
	 * 403: Sem permissão
	 * 404: Regra ou equipe não encontrada
	 * 409: Conflito com o estado atual
	 * 500: Erro do servidor
	 */
	#[NoAdminRequired]
	#[UserRateLimit(limit: 600, period: 3600)]
	#[ApiRoute(verb: 'DELETE', url: '/api/v1/projects/{id}/rules')]
	public function removeRule(int $id, string $subject, string $path): DataResponse {
		return $this->guard(function () use ($id, $subject, $path): DataResponse {
			$p = $this->adminProject($id);
			$this->acl->removeRule($p, $subject, $path, $this->uid());
			return new DataResponse($this->matrix->matrix($p), Http::STATUS_OK);
		});
	}

	private function uid(): string {
		$user = $this->session->getUser();
		if ($user === null) {
			// as rotas exigem login; isto só ocorre se a configuração do framework mudar
			throw new AccessDeniedException('Not logged in');
		}
		return $user->getUID();
	}

	/**
	 * Obra de que o usuário participa (qualquer papel)
	 *
	 * @throws AccessDeniedException também se a obra não existe (mesma resposta)
	 */
	private function memberProject(int $id): Project {
		$this->access->assertMember($this->uid(), $id);
		try {
			return $this->projectMapper->find($id);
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

	/** @return BimCdeProject */
	private function projectDto(Project $p, string $uid): array {
		return Dto::project(
			$p,
			array_map(static fn (Role $r) => $r->value, $this->access->getRoles($uid, $p->getId())),
			$this->teams->findByProject($p->getId()),
		);
	}

	private function displayName(Member $m): string {
		if ($m->getPrincipalType() === Member::PRINCIPAL_GROUP) {
			return $this->groups->get($m->getPrincipalId())?->getDisplayName() ?? $m->getPrincipalId();
		}
		return $this->users->getDisplayName($m->getPrincipalId()) ?? $m->getPrincipalId();
	}

	/**
	 * @param Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR $status
	 * @return DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 */
	private function error(int $status, string $message): DataResponse {
		return new DataResponse(['message' => $message], $status, []);
	}

	/**
	 * Executa a ação e traduz as exceções do domínio em respostas de erro
	 *
	 * @template S of Http::STATUS_*
	 * @template T
	 * @param callable(): DataResponse<S, T, array{}> $action
	 * @return DataResponse<S, T, array{}>|DataResponse<Http::STATUS_BAD_REQUEST|Http::STATUS_FORBIDDEN|Http::STATUS_NOT_FOUND|Http::STATUS_CONFLICT|Http::STATUS_INTERNAL_SERVER_ERROR, BimCdeError, array{}>
	 */
	private function guard(callable $action): DataResponse {
		try {
			$this->access->clearCache();
			return $action();
		} catch (AccessDeniedException) {
			return $this->error(Http::STATUS_FORBIDDEN, $this->l->t('You do not have access to this project or action.'));
		} catch (ProjectException $e) {
			return $this->error(match ($e->getKind()) {
				ProjectException::INVALID => Http::STATUS_BAD_REQUEST,
				ProjectException::NOT_FOUND => Http::STATUS_NOT_FOUND,
				ProjectException::CONFLICT => Http::STATUS_CONFLICT,
				default => Http::STATUS_INTERNAL_SERVER_ERROR,
			}, $e->getMessage());
		} catch (Throwable $e) {
			$this->logger->error('bimcde: erro na API', ['app' => Application::APP_ID, 'exception' => $e]);
			return $this->error(Http::STATUS_INTERNAL_SERVER_ERROR, $this->l->t('Unexpected error. See the server log.'));
		}
	}
}
