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
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\PathTraversalException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Model\Role;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\Folder;
use OCP\IL10N;
use OCP\Share\IManager as IShareManager;
use OCP\Share\IShare;

/**
 * Máscara de storage por obra (camada 2, ADR-001; etapa 1.6): ligar/desligar e regras finas.
 *
 * A máscara só existe em obras legadas (ADR-004) e começa **desligada** na importação: o
 * administrador cadastra as participações, confere com `bimcde:access:check` e só então liga.
 * Ligada, ela vale na requisição seguinte para todos os destinatários dos shares do dono.
 */
class AclService {
	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly AclRuleMapper $rules,
		private readonly TeamMapper $teams,
		private readonly StructureBuilder $builder,
		private readonly ProjectAccessService $access,
		private readonly AuditService $audit,
		private readonly IShareManager $shareManager,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
	) {
	}

	/** Se a obra está com a máscara ligada. */
	public function isEnabled(Project $project): bool {
		$settings = $project->getSettings();
		return is_array($settings) && ($settings['mask'] ?? false) === true;
	}

	/**
	 * Liga ou desliga a máscara da obra (só obras legadas).
	 *
	 * @throws ProjectException INVALID (obra ISO)
	 */
	public function setEnabled(Project $project, bool $enabled, string $actor): Project {
		$this->assertLegacy($project);
		if ($this->isEnabled($project) === $enabled) {
			return $project;
		}
		$settings = $project->getSettings() ?? [];
		$settings['mask'] = $enabled;
		$project->setSettings($settings);
		$project = $this->projects->update($project);
		$this->audit->log($project->getId(), $actor, $enabled ? 'project.mask_enabled' : 'project.mask_disabled', 'project', (string)$project->getId());
		return $project;
	}

	/**
	 * Compartilhamentos feitos **a partir** de dentro da pasta da obra que a máscara não alcança:
	 * links públicos e reshares de quem não é o dono. O acesso por eles não passa pela montagem
	 * mascarada, e as permissões ficaram fixadas na criação (ADR-001, achado 3).
	 *
	 * @return list<array{id: string, type: string, by: string, with: string, path: string, permissions: int}>
	 */
	public function unmaskedShares(Project $project): array {
		$root = $this->builder->projectRoot($project);
		$owner = $project->getOwnerUid();
		$out = [];
		// shares da própria pasta da obra (getSharesInFolder lista só os dos itens dentro dela)
		foreach ([IShare::TYPE_USER, IShare::TYPE_GROUP, IShare::TYPE_LINK, IShare::TYPE_EMAIL, IShare::TYPE_REMOTE] as $type) {
			try {
				$shares = $this->shareManager->getSharesBy($owner, $type, $root, true, -1);
			} catch (\Throwable) {
				// provedor ausente (ex.: app de compartilhamento por e-mail desativado)
				continue;
			}
			foreach ($shares as $share) {
				$this->collect($share, $owner, $root, $out);
			}
		}
		foreach ([$root, ...$this->subfolders($root)] as $folder) {
			foreach ($this->shareManager->getSharesInFolder($owner, $folder, true, true) as $list) {
				foreach ($list as $share) {
					$this->collect($share, $owner, $root, $out);
				}
			}
		}
		$unique = [];
		foreach ($out as $row) {
			$unique[$row['id']] = $row;
		}
		ksort($unique);
		return array_values($unique);
	}

	/** @return list<AclRule> */
	public function rules(Project $project): array {
		return $this->rules->findByProject($project->getId());
	}

	/** Sujeito de uma regra em texto (`team:ELE`, `role:lead`, `role:team_member@team:ELE`). */
	public function subjectLabel(AclRule $rule): string {
		$team = null;
		if ($rule->getTeamId() !== null) {
			try {
				$team = $this->teams->find($rule->getTeamId())->getCode();
			} catch (DoesNotExistException) {
				$team = '#' . $rule->getTeamId();
			}
		}
		return match (true) {
			$rule->getRole() !== null && $team !== null => 'role:' . $rule->getRole() . '@team:' . $team,
			$rule->getRole() !== null => 'role:' . (string)$rule->getRole(),
			default => 'team:' . (string)$team,
		};
	}

	/**
	 * Grava a regra (sujeito + caminho); se já existe, troca as permissões. READ é sempre
	 * mantido pelo resolvedor; SHARE é sempre retirado no modo legado.
	 *
	 * @throws ProjectException INVALID (sujeito, caminho ou permissões inválidos; obra ISO)
	 */
	public function setRule(Project $project, string $subject, string $path, int $permissions, string $actor): AclRule {
		$this->assertLegacy($project);
		[$role, $teamId] = $this->parseSubject($project, $subject);
		$path = $this->normalize($path);
		$permissions = ($permissions | Permission::READ) & ProjectService::PERMS_WORK;
		$rule = $this->findRule($project, $role, $teamId, $path);
		$old = $rule?->getPermissions();
		if ($rule === null) {
			$rule = new AclRule();
			$rule->setProjectId($project->getId());
			$rule->setRole($role);
			$rule->setTeamId($teamId);
			$rule->setPath($path);
			$rule->setPermissions($permissions);
			$rule->setCreatedAt($this->time->getTime());
			$rule->setCreatedBy($actor);
			$rule = $this->rules->insert($rule);
		} else {
			$rule->setPermissions($permissions);
			$rule = $this->rules->update($rule);
		}
		$this->audit->log($project->getId(), $actor, 'acl.set', 'acl_rule', (string)$rule->getId(), [
			'subject' => $subject, 'path' => $path, 'permissions' => $permissions, 'previous' => $old,
		]);
		return $rule;
	}

	/**
	 * Remove a regra do sujeito no caminho.
	 *
	 * @throws ProjectException INVALID (sujeito ou caminho inválidos), NOT_FOUND (não existe)
	 */
	public function removeRule(Project $project, string $subject, string $path, string $actor): void {
		$this->assertLegacy($project);
		[$role, $teamId] = $this->parseSubject($project, $subject);
		$path = $this->normalize($path);
		$rule = $this->findRule($project, $role, $teamId, $path);
		if ($rule === null) {
			throw new ProjectException($this->l->t('There is no rule for "%1$s" on "%2$s".', [$subject, $path === '' ? '/' : $path]), ProjectException::NOT_FOUND);
		}
		$this->rules->delete($rule);
		$this->audit->log($project->getId(), $actor, 'acl.removed', 'acl_rule', (string)$rule->getId(), [
			'subject' => $subject, 'path' => $path, 'permissions' => $rule->getPermissions(),
		]);
	}

	/**
	 * Converte permissões em texto: letras `r` (ler), `w` (alterar), `c` (criar), `d` (excluir),
	 * ou as palavras `read` (= r) e `work` (= rwcd).
	 *
	 * @throws ProjectException INVALID
	 */
	public function parsePermissions(string $value): int {
		$value = strtolower(trim($value));
		if ($value === 'read') {
			return Permission::READ;
		}
		if ($value === 'work') {
			return ProjectService::PERMS_WORK;
		}
		$map = ['r' => Permission::READ, 'w' => Permission::UPDATE, 'c' => Permission::CREATE, 'd' => Permission::DELETE];
		$bits = 0;
		foreach (str_split($value) as $ch) {
			if (!isset($map[$ch])) {
				throw new ProjectException($this->l->t('Invalid permissions "%s". Use letters r, w, c, d or the words read and work.', [$value]), ProjectException::INVALID);
			}
			$bits |= $map[$ch];
		}
		if ($bits === 0) {
			throw new ProjectException($this->l->t('Invalid permissions "%s". Use letters r, w, c, d or the words read and work.', [$value]), ProjectException::INVALID);
		}
		return $bits;
	}

	/** Permissões em letras (`rwcd`, `r`…), para exibição. */
	public static function permissionLetters(int $bits): string {
		$out = '';
		foreach (['r' => Permission::READ, 'w' => Permission::UPDATE, 'c' => Permission::CREATE, 'd' => Permission::DELETE] as $ch => $bit) {
			if (($bits & $bit) === $bit) {
				$out .= $ch;
			}
		}
		return $out;
	}

	/**
	 * @return array{0: ?string, 1: ?int} papel e id da equipe
	 * @throws ProjectException INVALID
	 */
	private function parseSubject(Project $project, string $subject): array {
		$role = null;
		$team = null;
		foreach (explode('@', trim($subject)) as $part) {
			[$kind, $value] = array_pad(explode(':', $part, 2), 2, '');
			if ($kind === 'role' && $role === null && Role::tryFrom($value) !== null) {
				$role = $value;
			} elseif ($kind === 'team' && $team === null && $value !== '') {
				try {
					$team = $this->teams->findByProjectAndCode($project->getId(), $value)->getId();
				} catch (DoesNotExistException $e) {
					throw new ProjectException($this->l->t('Team "%1$s" not found in project "%2$s".', [$value, $project->getCode()]), ProjectException::INVALID, $e);
				}
			} else {
				$role = $team = null;
				break;
			}
		}
		if ($role === null && $team === null) {
			throw new ProjectException($this->l->t('Invalid subject "%s". Use team:<TEAM>, role:<role> or role:<role>@team:<TEAM>.', [$subject]), ProjectException::INVALID);
		}
		return [$role, $team];
	}

	/** @throws ProjectException INVALID */
	private function normalize(string $path): string {
		try {
			$normalized = PathRuleResolver::normalize($path);
		} catch (PathTraversalException $e) {
			throw new ProjectException($this->l->t('Invalid path.'), ProjectException::INVALID, $e);
		}
		// Texto de usuário que vai para a tela e para a auditoria: sem caracteres de controle nem de
		// formatação (ex.: U+202E, que inverte a exibição) e com tamanho limitado.
		if (preg_match('/[\p{Cc}\p{Cf}]/u', $normalized) === 1 || strlen($normalized) > 1024) {
			throw new ProjectException($this->l->t('Invalid path.'), ProjectException::INVALID);
		}
		return $normalized;
	}

	private function findRule(Project $project, ?string $role, ?int $teamId, string $path): ?AclRule {
		foreach ($this->rules->findByProject($project->getId()) as $r) {
			if ($r->getRole() === $role && $r->getTeamId() === $teamId && ($r->getPath() ?? '') === $path) {
				return $r;
			}
		}
		return null;
	}

	/** @throws ProjectException INVALID */
	/** Regras só existem em obra legada e só mudam enquanto a obra está ativa (encerrada = só leitura). */
	private function assertLegacy(Project $project): void {
		if ($project->getMode() !== Project::MODE_LEGACY) {
			throw new ProjectException($this->l->t('The storage mask is only available for legacy projects. ISO projects use native shares.'), ProjectException::INVALID);
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project "%s" is closed.', [$project->getCode()]), ProjectException::INVALID);
		}
	}

	/** @return list<Folder> todas as subpastas (em profundidade) */
	private function subfolders(Folder $folder): array {
		$out = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($node instanceof Folder) {
				$out[] = $node;
				array_push($out, ...$this->subfolders($node));
			}
		}
		return $out;
	}

	/**
	 * @param array<int, array{id: string, type: string, by: string, with: string, path: string, permissions: int}> $out
	 */
	private function collect(IShare $share, string $owner, Folder $root, array &$out): void {
		$type = $share->getShareType();
		$isLinkLike = in_array($type, [IShare::TYPE_LINK, IShare::TYPE_EMAIL, IShare::TYPE_REMOTE], true);
		if (!$isLinkLike && $share->getSharedBy() === $owner) {
			// share do próprio dono para usuários e grupos: passa pela montagem mascarada
			return;
		}
		try {
			$path = (string)$root->getRelativePath($share->getNode()->getPath());
		} catch (\Throwable) {
			$path = '?';
		}
		$out[] = [
			'id' => $share->getId(),
			'type' => match ($type) {
				IShare::TYPE_LINK => 'link',
				IShare::TYPE_EMAIL => 'email',
				IShare::TYPE_REMOTE => 'federated',
				IShare::TYPE_GROUP => 'group',
				IShare::TYPE_USER => 'user',
				default => (string)$type,
			},
			'by' => $share->getSharedBy(),
			'with' => (string)$share->getSharedWith(),
			'path' => $path === '' ? '/' : $path,
			'permissions' => $share->getPermissions(),
		];
	}
}
