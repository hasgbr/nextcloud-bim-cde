<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCP\IAppConfig;
use OCP\IGroupManager;
use OCP\IUserManager;

/**
 * Quem pode criar obras: administradores do Nextcloud e membros dos grupos da configuração
 * `project_creators` (lista de ids de grupo; guia do administrador).
 */
class ProjectCreators {
	public const CONFIG_KEY = 'project_creators';

	public function __construct(
		private readonly IAppConfig $appConfig,
		private readonly IGroupManager $groups,
		private readonly IUserManager $users,
	) {
	}

	public function canCreate(string $uid): bool {
		if ($this->groups->isAdmin($uid)) {
			return true;
		}
		$allowed = $this->appConfig->getValueArray(Application::APP_ID, self::CONFIG_KEY, []);
		$user = $this->users->get($uid);
		if ($user === null || $allowed === []) {
			return false;
		}
		return array_intersect(array_map('strval', $allowed), array_map('strval', $this->groups->getUserGroupIds($user))) !== [];
	}
}
