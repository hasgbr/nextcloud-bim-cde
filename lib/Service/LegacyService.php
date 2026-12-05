<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\AclRule;
use OCA\BimCde\Db\AclRuleMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\PathTraversalException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ProjectTemplate;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use Throwable;

/**
 * Obras legadas (ADR-004): registro de uma pasta existente sem mover nada (`import`) e cópia
 * verificada do conteúdo para uma obra ISO (`migrate`).
 *
 * Nunca move, renomeia nem apaga arquivos da origem. A única exclusão possível é a de uma cópia
 * recém-criada pelo próprio `migrate` cujo sha256 não confere com a origem.
 */
class LegacyService {
	public const STATUS_COPIED = 'copied';
	public const STATUS_WOULD_COPY = 'would-copy';
	public const STATUS_IDENTICAL = 'identical';
	public const STATUS_CONFLICT = 'conflict';
	public const STATUS_FAILED = 'failed';
	public const STATUS_UNMAPPED = 'unmapped';

	public function __construct(
		private readonly ProjectService $projectService,
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly AclRuleMapper $aclRules,
		private readonly TemplateService $templates,
		private readonly StructureBuilder $builder,
		private readonly AuditService $audit,
		private readonly IRootFolder $rootFolder,
		private readonly IUserManager $users,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Registra uma pasta existente como obra legada (ADR-004). Não cria pastas, grupos nem shares.
	 *
	 * @param array<string, string> $map pasta (relativa à raiz da obra) → código da equipe; vazio = cada
	 *                                   subpasta imediata com nome de código de equipe válido
	 * @return array{project: ?Project, teams: array<string, string>, ignored: list<string>}
	 * @throws ProjectException INVALID, NOT_FOUND, CONFLICT ou FAILED (nada gravado)
	 */
	public function import(string $ownerUid, string $path, string $code, ?string $name, array $map, bool $dryRun, string $actor): array {
		$code = trim($code);
		if (preg_match(ProjectService::CODE_PATTERN, $code) !== 1) {
			throw new ProjectException($this->l->t('Invalid project code "%s". Use 2 to 16 capital letters, digits or hyphens, starting and ending with a letter or digit.', [$code]), ProjectException::INVALID);
		}
		if ($this->users->get($ownerUid) === null) {
			throw new ProjectException($this->l->t('User not found.'), ProjectException::NOT_FOUND);
		}
		try {
			$path = PathRuleResolver::normalize($path);
		} catch (PathTraversalException $e) {
			throw new ProjectException($this->l->t('Invalid path.'), ProjectException::INVALID, $e);
		}
		if ($path === '') {
			throw new ProjectException($this->l->t('The legacy folder cannot be the root of the user\'s files.'), ProjectException::INVALID);
		}
		$home = $this->rootFolder->getUserFolder($ownerUid);
		$root = $home->nodeExists($path) ? $home->get($path) : null;
		if (!$root instanceof Folder) {
			throw new ProjectException($this->l->t('Folder "%1$s" not found in the files of %2$s.', [$path, $ownerUid]), ProjectException::NOT_FOUND);
		}
		foreach ($this->projects->findAll() as $p) {
			if ($p->getCode() === $code) {
				throw new ProjectException($this->l->t('A project with the code "%s" already exists.', [$code]), ProjectException::CONFLICT);
			}
			$other = $p->getRootPath() ?? (ProjectService::BASE_FOLDER . '/' . $p->getCode());
			if ($p->getOwnerUid() === $ownerUid
				&& ($path === $other || str_starts_with($path, $other . '/') || str_starts_with($other, $path . '/'))) {
				throw new ProjectException($this->l->t('The folder overlaps the folder of project "%s".', [$p->getCode()]), ProjectException::CONFLICT);
			}
		}
		[$map, $ignored] = $this->resolveMap($root, $map);

		if ($dryRun) {
			return ['project' => null, 'teams' => $map, 'ignored' => $ignored];
		}
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			$project = new Project();
			$project->setCode($code);
			$project->setName($name !== null && trim($name) !== '' ? trim($name) : $root->getName());
			$project->setStatus(Project::STATUS_ACTIVE);
			$project->setMode(Project::MODE_LEGACY);
			$project->setOwnerUid($ownerUid);
			$project->setRootFileid($root->getId());
			$project->setRootPath($path);
			// template padrão: só para os rótulos de uma futura migração
			$project->setTemplate($this->templates->get(TemplateService::DEFAULT_ID)->toArray());
			$project->setSettings(['allow_reshare' => false, 'legacy_map' => $map]);
			$project->setCreatedAt($now);
			$project->setCreatedBy($actor);
			$project = $this->projects->insert($project);
			foreach ($map as $folder => $teamCode) {
				$team = new Team();
				$team->setProjectId($project->getId());
				$team->setCode($teamCode);
				$team->setName($teamCode);
				$team->setWipFileid($root->get((string)$folder)->getId());
				$team = $this->teams->insert($team);
				$rule = new AclRule();
				$rule->setProjectId($project->getId());
				$rule->setTeamId($team->getId());
				$rule->setPath((string)$folder);
				$rule->setPermissions(ProjectService::PERMS_WORK);
				$rule->setCreatedAt($now);
				$rule->setCreatedBy($actor);
				$this->aclRules->insert($rule);
			}
			$this->audit->log($project->getId(), $actor, 'project.imported', 'project', (string)$project->getId(), [
				'owner' => $ownerUid,
				'path' => $path,
				'teams' => $map,
				'ignored' => $ignored,
			]);
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw new ProjectException($this->l->t('The import failed and nothing was recorded: %s', [$e->getMessage()]), ProjectException::FAILED, $e);
		}
		return ['project' => $project, 'teams' => $map, 'ignored' => $ignored];
	}

	/**
	 * Valida o mapa pasta → equipe (ou o monta das subpastas imediatas).
	 *
	 * @param array<string, string> $map
	 * @return array{0: array<string, string>, 1: list<string>} mapa normalizado e pastas imediatas fora dele
	 */
	private function resolveMap(Folder $root, array $map): array {
		$subfolders = [];
		foreach ($root->getDirectoryListing() as $node) {
			if ($node instanceof Folder) {
				$subfolders[] = $node->getName();
			}
		}
		sort($subfolders);
		if ($map === []) {
			foreach ($subfolders as $f) {
				if (preg_match(ProjectTemplate::TEAM_CODE_PATTERN, $f) === 1) {
					$map[$f] = $f;
				}
			}
		}
		$out = [];
		foreach ($map as $folder => $teamCode) {
			try {
				$folder = PathRuleResolver::normalize((string)$folder);
			} catch (PathTraversalException $e) {
				throw new ProjectException($this->l->t('Invalid path.'), ProjectException::INVALID, $e);
			}
			$teamCode = trim($teamCode);
			if ($folder === '' || !$root->nodeExists($folder) || !$root->get($folder) instanceof Folder) {
				throw new ProjectException($this->l->t('Folder "%s" not found in the legacy project.', [$folder]), ProjectException::NOT_FOUND);
			}
			if (preg_match(ProjectTemplate::TEAM_CODE_PATTERN, $teamCode) !== 1) {
				throw new ProjectException($this->l->t('Invalid team code "%s". Use up to 16 capital letters, digits, hyphens or underscores.', [$teamCode]), ProjectException::INVALID);
			}
			if (in_array($teamCode, $out, true)) {
				throw new ProjectException($this->l->t('The team "%s" appears more than once in the map.', [$teamCode]), ProjectException::INVALID);
			}
			foreach (array_keys($out) as $other) {
				if ($folder === $other || str_starts_with($folder, $other . '/') || str_starts_with($other, $folder . '/')) {
					throw new ProjectException($this->l->t('The mapped folders "%1$s" and "%2$s" overlap.', [$other, $folder]), ProjectException::INVALID);
				}
			}
			$out[$folder] = $teamCode;
		}
		if ($out === []) {
			throw new ProjectException($this->l->t('No team folders found. Map them with --map FOLDER=TEAM.'), ProjectException::INVALID);
		}
		ksort($out);
		$ignored = [];
		foreach ($subfolders as $f) {
			$covered = false;
			foreach (array_keys($out) as $mapped) {
				if ($mapped === $f || str_starts_with($mapped, $f . '/')) {
					$covered = true;
				}
			}
			if (!$covered) {
				$ignored[] = $f;
			}
		}
		return [$out, $ignored];
	}

	/**
	 * Copia o conteúdo das pastas das equipes de uma obra legada para a área Compartilhado de uma
	 * obra ISO (ADR-004). Sem `$execute`, só simula.
	 *
	 * @return list<array{status: string, team: ?string, source: string, target: ?string, size: int, sha256: ?string}>
	 * @throws ProjectException INVALID (obras erradas ou equipes faltando) ou NOT_FOUND
	 */
	public function migrate(string $legacyCode, string $targetCode, bool $execute, string $actor): array {
		$legacy = $this->projectService->getByCode($legacyCode);
		if ($legacy->getMode() !== Project::MODE_LEGACY) {
			throw new ProjectException($this->l->t('Project "%s" is not a legacy project.', [$legacy->getCode()]), ProjectException::INVALID);
		}
		$target = $this->projectService->getActiveProject($this->projectService->getByCode($targetCode)->getId());
		if ($target->getMode() !== Project::MODE_ISO) {
			throw new ProjectException($this->l->t('The target project "%s" must use the ISO structure.', [$target->getCode()]), ProjectException::INVALID);
		}
		$settings = $legacy->getSettings() ?? [];
		/** @var array<string, string> $map */
		$map = is_array($settings['legacy_map'] ?? null) ? $settings['legacy_map'] : [];
		$missing = [];
		foreach (array_unique(array_values($map)) as $teamCode) {
			try {
				$this->teams->findByProjectAndCode($target->getId(), $teamCode);
			} catch (Throwable) {
				$missing[] = $teamCode;
			}
		}
		if ($missing !== []) {
			throw new ProjectException($this->l->t('The target project has no team(s) %s. Add them with bimcde:team:add first.', [implode(', ', $missing)]), ProjectException::INVALID);
		}
		$template = $this->projectService->templateOf($target);
		$shared = $this->builder->projectRoot($target)->get($template->root . '/' . $template->areas['shared']);
		$source = $this->builder->projectRoot($legacy);
		if (!$shared instanceof Folder) {
			throw new ProjectException($this->l->t('The folder structure of project "%s" is incomplete. Run the repair command.', [$target->getCode()]), ProjectException::FAILED);
		}
		$sharedRel = $template->root . '/' . $template->areas['shared'];

		$rows = [];
		foreach ($this->files($source, '') as [$rel, $file]) {
			$team = null;
			$sub = '';
			foreach ($map as $folder => $teamCode) {
				if (str_starts_with($rel, $folder . '/')) {
					$team = $teamCode;
					$sub = substr($rel, strlen($folder) + 1);
				}
			}
			$row = ['status' => self::STATUS_UNMAPPED, 'team' => $team, 'source' => $rel, 'target' => null, 'size' => (int)$file->getSize(), 'sha256' => null];
			if ($team !== null) {
				$row['target'] = $sharedRel . '/' . $team . '/' . $sub;
				$row['sha256'] = $file->hash('sha256');
				[$row['status'], $row['sha256']] = $this->copyOne($file, $row['sha256'], $shared, $team . '/' . $sub, $execute);
			}
			$rows[] = $row;
		}

		if ($execute) {
			$counts = array_count_values(array_column($rows, 'status'));
			foreach ([$target, $legacy] as $p) {
				$this->audit->log($p->getId(), $actor, 'project.migrated', 'project', (string)$p->getId(), [
					'from' => $legacy->getCode(),
					'to' => $target->getCode(),
					'counts' => $counts,
				]);
			}
		}
		return $rows;
	}

	/**
	 * @return array{0: string, 1: string} status e sha256 da origem
	 */
	private function copyOne(File $file, string $hash, Folder $shared, string $relTarget, bool $execute): array {
		$dir = dirname($relTarget);
		$name = basename($relTarget);
		$parent = $shared;
		foreach ($dir === '.' ? [] : explode('/', $dir) as $seg) {
			if ($parent->nodeExists($seg)) {
				$next = $parent->get($seg);
				if (!$next instanceof Folder) {
					return [self::STATUS_CONFLICT, $hash];
				}
				$parent = $next;
			} elseif (!$execute) {
				return [self::STATUS_WOULD_COPY, $hash];
			} else {
				$parent = $parent->newFolder($seg);
			}
		}
		if ($parent->nodeExists($name)) {
			$existing = $parent->get($name);
			return [$existing instanceof File && $existing->hash('sha256') === $hash ? self::STATUS_IDENTICAL : self::STATUS_CONFLICT, $hash];
		}
		if (!$execute) {
			return [self::STATUS_WOULD_COPY, $hash];
		}
		try {
			$copy = $file->copy($parent->getPath() . '/' . $name);
		} catch (Throwable) {
			return [self::STATUS_FAILED, $hash];
		}
		if (!$copy instanceof File || $copy->hash('sha256') !== $hash || $file->hash('sha256') !== $hash) {
			// só a cópia recém-criada pode ser apagada; a origem nunca
			try {
				$copy->delete();
			} catch (Throwable) {
			}
			return [self::STATUS_FAILED, $hash];
		}
		return [self::STATUS_COPIED, $hash];
	}

	/**
	 * Arquivos de uma pasta, recursivo, em ordem de caminho.
	 *
	 * @return \Generator<array{0: string, 1: File}>
	 */
	private function files(Folder $folder, string $prefix): \Generator {
		$nodes = $folder->getDirectoryListing();
		usort($nodes, static fn (Node $a, Node $b) => strcmp($a->getName(), $b->getName()));
		foreach ($nodes as $node) {
			$rel = $prefix === '' ? $node->getName() : $prefix . '/' . $node->getName();
			if ($node instanceof Folder) {
				yield from $this->files($node, $rel);
			} elseif ($node instanceof File) {
				yield [$rel, $node];
			}
		}
	}
}
