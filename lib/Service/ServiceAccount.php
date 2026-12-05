<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\IUser;
use OCP\IUserManager;

/**
 * A conta de serviço que guarda os arquivos de todas as obras (D2). Configurável em
 * `occ config:app:set bimcde service_account --value=<uid>` (padrão `cde`).
 *
 * Infraestrutura crítica: nunca excluir nem desativar (ADR-001, achado 5; etapas 1.9 e 1.10).
 */
class ServiceAccount {
	public const DEFAULT_UID = 'cde';

	public function __construct(
		private readonly IAppConfig $config,
		private readonly IUserManager $users,
		private readonly IRootFolder $root,
		private readonly IL10N $l,
	) {
	}

	public function uid(): string {
		return $this->config->getValueString(Application::APP_ID, 'service_account', self::DEFAULT_UID);
	}

	/** @throws ProjectException se a conta não existir */
	public function user(): IUser {
		$user = $this->users->get($this->uid());
		if ($user === null) {
			throw new ProjectException($this->l->t('The service account "%s" that stores the project files does not exist. Create it before creating projects.', [$this->uid()]), ProjectException::FAILED);
		}
		return $user;
	}

	/**
	 * Pasta de arquivos da conta de serviço.
	 *
	 * @throws ProjectException se a conta não existir
	 */
	public function folder(): Folder {
		return $this->root->getUserFolder($this->user()->getUID());
	}
}
