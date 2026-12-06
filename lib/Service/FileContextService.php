<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ProjectTemplate;
use OCA\BimCde\Model\Role;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Constants;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;

/**
 * Descobre a que obra, área e equipe pertence um arquivo ou pasta que o usuário está vendo
 * (aba "CDE" da barra lateral do Files, etapa 1.8).
 *
 * Segurança: o `fileId` vem do cliente e nunca é confiado. Primeiro ele é resolvido na **home do
 * próprio usuário**; se o usuário não o enxerga, a resposta é "não encontrado" (sem revelar se o
 * item existe). Só então se procura, entre as obras de que o usuário participa, a que contém o item.
 * A permissão devolvida é a que o Nextcloud calcula para o usuário (inclui a máscara da camada 2).
 */
class FileContextService {
	/** @var array<int, list<\OCA\BimCde\Db\AclRule>> regras por obra, lidas uma vez por requisição */
	private array $rulesCache = [];
	/** @var array<string, array{code: string, name: string}> */
	private array $teamCache = [];

	public function __construct(
		private readonly IRootFolder $rootFolder,
		private readonly ProjectAccessService $access,
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly AclRuleMapper $aclRules,
		private readonly StructureBuilder $builder,
		private readonly ProjectService $projectService,
	) {
	}

	/**
	 * @return ?array{
	 *     inProject: bool,
	 *     project: ?array{id: int, code: string, name: string, mode: string},
	 *     area: ?string,
	 *     team: ?array{code: string, name: string},
	 *     roles: list<string>,
	 *     permissions: int,
	 *     canWrite: bool,
	 *     isDir: bool,
	 *     name: string,
	 * } null se o usuário não enxerga o item
	 */
	public function resolve(string $uid, int $fileId): ?array {
		$node = $this->rootFolder->getUserFolder($uid)->getFirstNodeById($fileId);
		if ($node === null) {
			return null;
		}
		$isDir = $node instanceof Folder;
		$permissions = $node->getPermissions();
		$base = [
			'inProject' => false,
			'project' => null,
			'area' => null,
			'team' => null,
			'roles' => [],
			'permissions' => $permissions,
			'canWrite' => ($permissions & ($isDir ? Constants::PERMISSION_CREATE : Constants::PERMISSION_UPDATE)) !== 0,
			'isDir' => $isDir,
			'name' => $node->getName(),
		];

		foreach ($this->access->projectIdsOf($uid) as $pid) {
			try {
				$project = $this->projects->find($pid);
				$rel = $this->relativePath($project, $fileId);
			} catch (DoesNotExistException|ProjectException) {
				continue;
			}
			if ($rel === null) {
				continue;
			}
			[$area, $teamCode] = $this->classify($project, $rel);
			return [
				'inProject' => true,
				'project' => ['id' => $project->getId(), 'code' => $project->getCode(), 'name' => $project->getName(), 'mode' => $project->getMode()],
				'area' => $area,
				'team' => $teamCode === null ? null : $this->team($project, $teamCode),
				'roles' => array_map(static fn (Role $r) => $r->value, $this->access->getRoles($uid, $pid)),
			] + $base;
		}
		return $base;
	}

	/**
	 * Área e equipe de um caminho dentro da obra (usado também pela lista de modelos do visualizador).
	 *
	 * @param string $rel caminho relativo à pasta da obra, sem barras nas pontas
	 * @return array{0: ?string, 1: ?string} área e código da equipe
	 */
	public function classify(Project $project, string $rel): array {
		return $project->getMode() === Project::MODE_LEGACY
			? $this->classifyLegacy($project, $rel)
			: $this->classifyIso($this->projectService->templateOf($project), $rel);
	}

	/**
	 * Caminho do item relativo à pasta da obra no storage do dono, ou null se não está na obra.
	 *
	 * @throws ProjectException se a pasta da obra não existe
	 */
	private function relativePath(Project $project, int $fileId): ?string {
		$root = $this->builder->projectRoot($project);
		$node = $root->getFirstNodeById($fileId);
		if (!$node instanceof Node) {
			return null;
		}
		return trim($root->getRelativePath($node->getPath()) ?? '', '/');
	}

	/**
	 * Obra ISO: áreas pelo template (`WIP/<EQ>`, `Obra/<área>/<EQ>`, `_STAGING`).
	 *
	 * @return array{0: ?string, 1: ?string} área e código da equipe
	 */
	private function classifyIso(ProjectTemplate $template, string $rel): array {
		if ($rel === '') {
			return ['root', null];
		}
		$segs = explode('/', $rel);
		if ($segs[0] === $template->wip) {
			return ['wip', $segs[1] ?? null];
		}
		if ($segs[0] === $template->staging) {
			return ['staging', null];
		}
		if ($segs[0] === $template->root) {
			$area = isset($segs[1]) ? array_search($segs[1], $template->areas, true) : false;
			if ($area === false) {
				return ['root', null];
			}
			return [(string)$area, in_array($area, ProjectTemplate::TEAM_AREAS, true) ? ($segs[2] ?? null) : null];
		}
		return [null, null];
	}

	/**
	 * Obra legada: a equipe é a da regra de prefixo mais longo que cobre o caminho (mapa de pastas).
	 *
	 * @return array{0: ?string, 1: ?string}
	 */
	private function classifyLegacy(Project $project, string $rel): array {
		$best = null;
		$bestLen = -1;
		foreach ($this->rulesCache[$project->getId()] ??= $this->aclRules->findByProject($project->getId()) as $rule) {
			$path = $rule->getPath() ?? '';
			$covers = $path !== '' && ($rel === $path || str_starts_with($rel, $path . '/'));
			if ($rule->getRole() === null && $rule->getTeamId() !== null && $covers && strlen($path) > $bestLen) {
				$best = $rule->getTeamId();
				$bestLen = strlen($path);
			}
		}
		$code = null;
		if ($best !== null) {
			try {
				$code = $this->teams->find($best)->getCode();
			} catch (DoesNotExistException) {
			}
		}
		return ['legacy', $code];
	}

	/** @return array{code: string, name: string} */
	public function team(Project $project, string $code): array {
		$key = $project->getId() . ':' . $code;
		if (isset($this->teamCache[$key])) {
			return $this->teamCache[$key];
		}
		try {
			$team = $this->teams->findByProjectAndCode($project->getId(), $code);
			return $this->teamCache[$key] = ['code' => $team->getCode(), 'name' => $team->getName()];
		} catch (DoesNotExistException) {
			return $this->teamCache[$key] = ['code' => $code, 'name' => $code];
		}
	}
}
