<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\AreaPermissions;
use OCA\BimCde\Model\Role;
use OCP\IL10N;
use Psr\Log\LoggerInterface;

/**
 * Edição das permissões por papel e área de uma obra ISO pela aba "Permissões" (ADR-011).
 *
 * Grava o nível em `settings['area_permissions']` e aplica pelo RepairService, que cria, ajusta ou
 * remove os shares e os grupos de papel e sincroniza os membros. Assim a criação, o reparo, a
 * reconciliação e a edição seguem a mesma tabela (RepairService::expectedShares).
 */
class AreaPermissionService {
	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly RepairService $repair,
		private readonly ProjectAccessService $access,
		private readonly AuditService $audit,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * Muda o nível de uma célula papel × área.
	 *
	 * @param string $level none, read ou write
	 * @param bool $confirmed confirmação expressa; obrigatória nas áreas sensíveis
	 *                        (AreaPermissions::SENSITIVE)
	 * @param string $actor uid do administrador da obra (a rota já conferiu o papel)
	 * @return Project a obra com as configurações novas
	 * @throws ProjectException INVALID (obra legada, papel, área ou nível inválidos, falta a
	 *                          confirmação) ou CONFLICT (obra encerrada)
	 */
	public function set(Project $project, string $role, string $area, string $level, bool $confirmed, string $actor): Project {
		if ($project->getMode() !== Project::MODE_ISO) {
			throw new ProjectException($this->l->t('Only ISO projects have permissions by role and area. In legacy projects, use the storage mask rules.'), ProjectException::INVALID);
		}
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project is closed: its permissions can no longer be changed.'), ProjectException::CONFLICT);
		}
		$r = Role::tryFrom($role);
		if ($r === null || !in_array($area, AreaPermissions::AREAS, true) || !in_array($level, AreaPermissions::LEVELS, true)) {
			throw new ProjectException($this->l->t('Invalid role, area or permission level.'), ProjectException::INVALID);
		}
		if (!in_array($level, AreaPermissions::options($r, $area), true)) {
			throw new ProjectException($this->l->t('This permission cannot be set for this role and area.'), ProjectException::INVALID);
		}
		$before = AreaPermissions::level($project->getSettings(), $r, $area);
		if ($before === $level) {
			return $project;
		}
		if (AreaPermissions::isSensitive($area) && !$confirmed) {
			throw new ProjectException($this->l->t('Changing this area bypasses the ISO 19650 workflow and needs an express confirmation.'), ProjectException::INVALID);
		}

		$project->setSettings(AreaPermissions::with($project->getSettings(), $r, $area, $level));
		$project = $this->projects->update($project);
		$problems = array_values(array_filter(
			$this->repair->repair($project, false, false, $actor, false),
			static fn (array $f): bool => $f['status'] === RepairService::ERROR || $f['status'] === RepairService::WARNING,
		));
		$this->access->clearCache();
		$this->audit->log($project->getId(), $actor, 'project.permissions_changed', 'project', (string)$project->getId(), [
			'role' => $r->value,
			'area' => $area,
			'from' => $before,
			'to' => $level,
			'confirmed' => AreaPermissions::isSensitive($area),
		]);
		if ($problems !== []) {
			// a configuração ficou gravada; o repair registrou o que faltou e o administrador vê na verificação
			$this->logger->warning('bimcde: permissões alteradas com pendências no reparo', ['app' => 'bimcde', 'problems' => $problems]);
		}
		return $project;
	}
}
