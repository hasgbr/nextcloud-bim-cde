<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShare;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\AreaPermissions;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Model\ProjectTemplate;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\Files\Folder;
use OCP\IGroupManager;
use OCP\IL10N;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Cria obras e equipes na camada 1 (shares nativos; docs/PLANO.md etapa 1.3).
 *
 * Estrutura na conta de serviço (nomes vindos do template):
 * ```
 * CDE/<CÓDIGO>/
 *    <wip>/<EQUIPE>/          share RW (sem SHARE) → grupo da equipe
 *    <staging>/               nunca compartilhado
 *    <root>/                  share READ → membros
 *       <mgmt>/               share RW → gestão
 *       <shared>/<EQUIPE>/
 *       <published>/<EQUIPE>/ (<published> share READ → leitores)
 *       <archived>/<EQUIPE>/
 *       <reference>/          share RW → gestão
 * ```
 * Cada share é criado com o alvo `/CDE/<CÓDIGO> – <rótulo>`; o MountPointListener cria a pasta
 * `/CDE` do destinatário quando falta (R-07).
 *
 * Sem transação de banco englobando arquivos e shares: cada efeito registra sua compensação e,
 * em qualquer falha, tudo é desfeito em ordem inversa (ADR-003). Nada que já existia é alterado:
 * pasta, grupo ou código existentes geram conflito **antes** de qualquer efeito.
 *
 * Não verifica autorização: quem chama (controller, comando occ) usa o ProjectAccessService.
 */
class ProjectService {
	/** Pasta, na conta de serviço, que contém as obras. */
	public const BASE_FOLDER = 'CDE';
	/** Pasta, na home de cada membro, onde ficam as montagens das obras. */
	public const MOUNT_PARENT = '/CDE';
	public const CODE_PATTERN = '/^[A-Z0-9][A-Z0-9-]{0,14}[A-Z0-9]$/';
	/** Permissões das áreas de trabalho (WIP, gestão): sem SHARE (sem reshare; ADR-001 achado 3). */
	public const PERMS_WORK = Permission::READ | Permission::UPDATE | Permission::CREATE | Permission::DELETE;
	/** Tamanho máximo da descrição (caracteres). */
	public const DESCRIPTION_MAX = 4000;

	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly ProjectShareMapper $projectShares,
		private readonly MemberMapper $members,
		private readonly AclRuleMapper $aclRules,
		private readonly TemplateService $templates,
		private readonly ServiceAccount $serviceAccount,
		private readonly IGroupManager $groups,
		private readonly GroupSyncService $groupSync,
		private readonly StructureBuilder $builder,
		private readonly AuditService $audit,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Cria a obra: registro, pastas, grupos, shares e as equipes do template.
	 *
	 * @param string $actor uid de quem cria (auditoria)
	 * @throws ProjectException INVALID (dados), CONFLICT (código ou pasta já existem) ou FAILED
	 *                          (erro do servidor; tudo foi desfeito)
	 */
	public function create(string $code, string $name, string $templateId, string $actor, ?string $description = null): Project {
		$code = trim($code);
		$name = trim($name);
		if (preg_match(self::CODE_PATTERN, $code) !== 1) {
			throw new ProjectException($this->l->t('Invalid project code "%s". Use 2 to 16 capital letters, digits or hyphens, starting and ending with a letter or digit.', [$code]), ProjectException::INVALID);
		}
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ProjectException($this->l->t('The project name must have between 1 and 255 characters.'), ProjectException::INVALID);
		}
		$template = $this->templates->get($templateId);
		$owner = $this->serviceAccount->user()->getUID();
		$home = $this->serviceAccount->folder();
		if ($this->codeExists($code)) {
			throw new ProjectException($this->l->t('A project with the code "%s" already exists.', [$code]), ProjectException::CONFLICT);
		}
		if ($home->nodeExists(self::BASE_FOLDER . '/' . $code)) {
			throw new ProjectException($this->l->t('The folder "%s" already exists in the service account. Choose another code or move the folder away.', [self::BASE_FOLDER . '/' . $code]), ProjectException::CONFLICT);
		}

		$comp = new Compensation($this->logger);
		$project = null;
		try {
			$project = $this->insertProject($code, $name, $description, $template, $owner, $actor);
			$pid = $project->getId();
			$comp->add('rows', function () use ($pid): void {
				$this->deleteRows($pid);
			});

			$base = $this->builder->ensureFolder($home, self::BASE_FOLDER, $comp);
			$root = $this->builder->folder($base, $code, $comp);
			$tree = $this->builder->folder($root, $template->root, $comp);
			$areas = [];
			foreach (ProjectTemplate::AREAS as $area) {
				$areas[$area] = $this->builder->folder($tree, $template->areas[$area], $comp);
			}
			$wip = $this->builder->folder($root, $template->wip, $comp);
			$this->builder->folder($root, $template->staging, $comp);

			$gMembers = $this->builder->group(ManagedGroups::members($pid), $code . ' – ' . $template->groups['members'], $comp);
			$gReaders = $this->builder->group(ManagedGroups::readers($pid), $code . ' – ' . $template->groups['readers'], $comp);

			$settings = $project->getSettings() ?? [];
			$rootPerms = Permission::READ | (($settings['allow_reshare'] ?? false) === true ? Permission::SHARE : 0);
			$this->builder->share($project, ProjectShare::KIND_ROOT, null, $tree, $gMembers, $rootPerms, $template->mounts['root'], $comp);
			$this->builder->share($project, ProjectShare::KIND_PUBLISHED, null, $areas['published'], $gReaders, Permission::READ, $template->mounts['published'], $comp);
			// escrita de Gestão e Referência (e o que mais a configuração der): shares por papel, ADR-011
			$roleGroups = [];
			foreach (AreaPermissions::rolesWithGrants($settings) as $role) {
				$roleGroups[$role->value] = $this->builder->group(ManagedGroups::role($pid, $role), $code . ' – ' . $template->roleGroupLabel($role), $comp);
			}
			foreach (AreaPermissions::grants($settings) as $g) {
				$kind = self::shareKindOf($g['area']);
				if ($kind === ProjectShare::KIND_WIP) {
					continue; // ainda não há equipes; createTeam cria
				}
				$this->builder->share($project, $kind, null, $areas[$g['area']], $roleGroups[$g['role']->value], $g['bits'], $this->builder->mountLabel($template, $kind, null), $comp);
			}

			foreach ($template->teams as $t) {
				$this->createTeam($project, $template, $t['code'], $t['name'], null, $wip, $areas, $comp);
			}

			$project->setRootFileid($root->getId());
			$project->setWipFileid($wip->getId());
			$project = $this->projects->update($project);

			$this->audit->log($pid, $actor, 'project.created', 'project', (string)$pid, [
				'code' => $code,
				'template' => $template->id,
				'teams' => array_column($template->teams, 'code'),
			]);
			$comp->commit();
			return $project;
		} catch (Throwable $e) {
			$this->fail($e, $comp, $project?->getId(), $actor, 'project.create_failed', ['code' => $code]);
		}
	}

	/**
	 * Cria uma equipe numa obra existente: pasta WIP, subpastas por área, grupo e share do WIP.
	 *
	 * @throws ProjectException
	 */
	public function addTeam(int $projectId, string $code, string $name, string $actor, ?string $organization = null): Team {
		$code = trim($code);
		$name = trim($name);
		$project = $this->getActiveProject($projectId);
		if ($project->getMode() !== Project::MODE_ISO) {
			throw new ProjectException($this->l->t('The teams of a legacy project come from the folder map of the import.'), ProjectException::INVALID);
		}
		$template = $this->templateOf($project);
		$this->validateTeam($project, $code, $name);
		$root = $this->builder->projectRoot($project);
		try {
			$wip = $root->get($template->wip);
			$tree = $root->get($template->root);
			if (!$wip instanceof Folder || !$tree instanceof Folder) {
				throw new \RuntimeException('estrutura inválida');
			}
			$areas = [];
			foreach (ProjectTemplate::TEAM_AREAS as $area) {
				$areas[$area] = $tree->get($template->areas[$area]);
			}
		} catch (Throwable $e) {
			throw new ProjectException($this->l->t('The folder structure of project "%s" is incomplete. Run the repair command.', [$project->getCode()]), ProjectException::FAILED, $e);
		}

		$comp = new Compensation($this->logger);
		try {
			$team = $this->createTeam($project, $template, $code, $name, $organization, $wip, $areas, $comp);
			$this->groupSync->sync($projectId);
			$this->audit->log($projectId, $actor, 'team.created', 'team', (string)$team->getId(), ['code' => $code]);
			$comp->commit();
			return $team;
		} catch (Throwable $e) {
			$this->fail($e, $comp, $projectId, $actor, 'team.create_failed', ['code' => $code]);
		}
	}

	/**
	 * Obra ativa pelo id.
	 *
	 * @throws ProjectException NOT_FOUND ou INVALID (obra encerrada)
	 */
	public function getActiveProject(int $projectId): Project {
		try {
			$project = $this->projects->find($projectId);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Project not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project "%s" is closed.', [$project->getCode()]), ProjectException::INVALID);
		}
		return $project;
	}

	/**
	 * Obra pelo código (ativa ou não).
	 *
	 * @throws ProjectException NOT_FOUND
	 */
	public function getByCode(string $code): Project {
		try {
			return $this->projects->findByCode(trim($code));
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Project "%s" not found.', [$code]), ProjectException::NOT_FOUND, $e);
		}
	}

	/**
	 * Altera nome e/ou descrição da obra (o código, a estrutura e os grupos não mudam).
	 *
	 * @param ?string $name null = mantém
	 * @param ?string $description null = mantém; '' = apaga
	 * @throws ProjectException NOT_FOUND, INVALID
	 */
	public function update(int $projectId, ?string $name, ?string $description, string $actor): Project {
		$project = $this->getActiveProject($projectId);
		$changes = [];
		if ($name !== null) {
			$name = trim($name);
			if ($name === '' || mb_strlen($name) > 255) {
				throw new ProjectException($this->l->t('The project name must have between 1 and 255 characters.'), ProjectException::INVALID);
			}
			if ($name !== $project->getName()) {
				$changes['name'] = [$project->getName(), $name];
				$project->setName($name);
			}
		}
		if ($description !== null) {
			$description = trim($description) === '' ? null : trim($description);
			if ($description !== null && mb_strlen($description) > self::DESCRIPTION_MAX) {
				throw new ProjectException($this->l->t('The description must have at most %d characters.', [self::DESCRIPTION_MAX]), ProjectException::INVALID);
			}
			if ($description !== $project->getDescription()) {
				$changes['description'] = [$project->getDescription(), $description];
				$project->setDescription($description);
			}
		}
		if ($changes === []) {
			return $project;
		}
		$project = $this->projects->update($project);
		$this->audit->log($projectId, $actor, 'project.updated', 'project', (string)$projectId, $changes);
		return $project;
	}

	/**
	 * Pastas estruturais da obra, relativas à raiz: as do template (obra ISO) ou as pastas das
	 * equipes do mapa de importação (obra legada). A raiz é sempre estrutural (PathRuleResolver).
	 *
	 * @return list<string>
	 */
	public function structuralPaths(Project $project): array {
		if ($project->getMode() === Project::MODE_LEGACY) {
			$settings = $project->getSettings() ?? [];
			$map = is_array($settings['legacy_map'] ?? null) ? $settings['legacy_map'] : [];
			return array_map('strval', array_keys($map));
		}
		$codes = array_map(static fn (Team $t) => $t->getCode(), $this->teams->findByProject($project->getId()));
		return $this->templateOf($project)->structuralPaths($codes);
	}

	/**
	 * Tipo de share (`bimcde_shares.kind`) de uma área da matriz de permissões.
	 *
	 * @throws \InvalidArgumentException área desconhecida
	 */
	public static function shareKindOf(string $area): string {
		return match ($area) {
			'mgmt' => ProjectShare::KIND_MGMT,
			'shared' => ProjectShare::KIND_SHARED,
			'published' => ProjectShare::KIND_PUBLISHED,
			'archived' => ProjectShare::KIND_ARCHIVED,
			'reference' => ProjectShare::KIND_REF,
			'wip_other' => ProjectShare::KIND_WIP,
			default => throw new \InvalidArgumentException('área desconhecida: ' . $area),
		};
	}

	/** Template gravado na obra. */
	public function templateOf(Project $project): ProjectTemplate {
		return ProjectTemplate::fromArray($project->getTemplate() ?? []);
	}

	/**
	 * @param array<string, Folder|\OCP\Files\Node> $areas pastas das áreas (ao menos TEAM_AREAS)
	 */
	private function createTeam(Project $project, ProjectTemplate $template, string $code, string $name, ?string $organization, Folder $wip, array $areas, Compensation $comp): Team {
		$pid = $project->getId();
		ProjectTemplate::assertTeamCode($code);
		$wipTeam = $this->builder->folder($wip, $code, $comp);
		foreach (ProjectTemplate::TEAM_AREAS as $area) {
			$folder = $areas[$area];
			if (!$folder instanceof Folder) {
				throw new \RuntimeException('área não é pasta: ' . $area);
			}
			$this->builder->folder($folder, $code, $comp);
		}
		$gid = ManagedGroups::team($pid, $code);
		$group = $this->builder->group($gid, $project->getCode() . ' – ' . $template->teamGroupLabel($code), $comp);

		$team = new Team();
		$team->setProjectId($pid);
		$team->setCode($code);
		$team->setName($name);
		$team->setOrganization($organization);
		$team->setWipFileid($wipTeam->getId());
		$team->setGroupId($gid);
		$team = $this->teams->insert($team);
		$comp->add('team row', function () use ($team): void {
			$this->teams->delete($team);
		});

		$this->builder->share($project, ProjectShare::KIND_WIP, $team->getId(), $wipTeam, $group, self::PERMS_WORK, $template->wipMountLabel($code), $comp);
		// papéis com acesso ao WIP das outras equipes (aba "Permissões", ADR-011)
		foreach (AreaPermissions::grants($project->getSettings()) as $g) {
			if ($g['area'] !== 'wip_other') {
				continue;
			}
			$roleGroup = $this->groups->get(ManagedGroups::role($pid, $g['role']));
			if ($roleGroup === null) {
				continue; // o repair recria o grupo e o share
			}
			$row = $this->builder->share($project, ProjectShare::KIND_WIP, $team->getId(), $wipTeam, $roleGroup, $g['bits'], $template->wipMountLabel($code), $comp);
			$this->groupSync->placeShareForGroup((int)$row->getNcShareId(), $roleGroup->getGID());
		}
		return $team;
	}

	private function validateTeam(Project $project, string $code, string $name): void {
		if (preg_match(ProjectTemplate::TEAM_CODE_PATTERN, $code) !== 1) {
			throw new ProjectException($this->l->t('Invalid team code "%s". Use up to 16 capital letters, digits, hyphens or underscores.', [$code]), ProjectException::INVALID);
		}
		if ($name === '' || mb_strlen($name) > 255) {
			throw new ProjectException($this->l->t('The team name must have between 1 and 255 characters.'), ProjectException::INVALID);
		}
		try {
			$this->teams->findByProjectAndCode($project->getId(), $code);
			throw new ProjectException($this->l->t('The team "%s" already exists in this project.', [$code]), ProjectException::CONFLICT);
		} catch (DoesNotExistException) {
		}
		if ($this->groups->groupExists(ManagedGroups::team($project->getId(), $code))) {
			throw new ProjectException($this->l->t('The group for team "%s" already exists. Run the repair command.', [$code]), ProjectException::CONFLICT);
		}
	}

	private function codeExists(string $code): bool {
		try {
			$this->projects->findByCode($code);
			return true;
		} catch (DoesNotExistException) {
			return false;
		}
	}

	private function insertProject(string $code, string $name, ?string $description, ProjectTemplate $template, string $owner, string $actor): Project {
		$p = new Project();
		$p->setCode($code);
		$p->setName($name);
		$p->setDescription($description === null || trim($description) === '' ? null : trim($description));
		$p->setOwnerUid($owner);
		$p->setRootPath(self::BASE_FOLDER . '/' . $code);
		$p->setTemplate($template->toArray());
		$p->setSettings(['allow_reshare' => false]);
		$p->setCreatedAt($this->time->getTime());
		$p->setCreatedBy($actor);
		try {
			return $this->projects->insert($p);
		} catch (DbException $e) {
			if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				throw new ProjectException($this->l->t('A project with the code "%s" already exists.', [$code]), ProjectException::CONFLICT, $e);
			}
			throw $e;
		}
	}

	/** Apaga as linhas do app ligadas à obra (a auditoria fica). */
	private function deleteRows(int $projectId): void {
		$this->projectShares->deleteByProject($projectId);
		$this->members->deleteByProject($projectId);
		$this->aclRules->deleteByProject($projectId);
		$this->teams->deleteByProject($projectId);
		$this->projects->delete($this->projects->find($projectId));
	}

	/**
	 * Desfaz, audita e relança como ProjectException.
	 *
	 * @param array<string, mixed> $data
	 * @return never
	 */
	private function fail(Throwable $e, Compensation $comp, ?int $projectId, string $actor, string $action, array $data): never {
		$notUndone = $comp->rollback();
		$this->logger->error('bimcde: ' . $action, ['app' => 'bimcde', 'exception' => $e, 'not_undone' => $notUndone]);
		try {
			// a obra pode ter sido apagada pela compensação: id só nos dados
			$this->audit->log($action === 'project.create_failed' ? null : $projectId, $actor, $action, 'project', $projectId === null ? null : (string)$projectId, $data + [
				'error' => $e instanceof ProjectException ? $e->getMessage() : get_class($e),
				'not_undone' => $notUndone,
			]);
		} catch (Throwable $auditError) {
			$this->logger->error('bimcde: falha ao auditar ' . $action, ['app' => 'bimcde', 'exception' => $auditError]);
		}
		if ($e instanceof ProjectException && $notUndone === []) {
			throw $e;
		}
		$message = $notUndone === []
			? $this->l->t('The operation failed and all changes were undone. See the server log for details.')
			: $this->l->t('The operation failed and some changes could not be undone. Run the repair command and see the server log.');
		throw new ProjectException($message, ProjectException::FAILED, $e);
	}
}
