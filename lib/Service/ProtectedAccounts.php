<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\ProjectMapper;
use OCP\IAppConfig;
use OCP\IUserManager;
use Throwable;

/**
 * Lista de contas protegidas (`occ config:app:get bimcde protected_accounts`): contas que não
 * podem fazer login e (etapa 1.10) não podem ser excluídas. A conta de serviço entra nela
 * quando o administrador roda `occ bimcde:service-account:harden`.
 *
 * Os uids são comparados sem diferenciar maiúsculas, porque o backend de banco do Nextcloud
 * resolve `CDE` e `cde` para a mesma conta.
 */
class ProtectedAccounts {
	public const KEY = 'protected_accounts';

	public function __construct(
		private readonly IAppConfig $config,
		private readonly IUserManager $users,
		private readonly ProjectMapper $projects,
	) {
	}

	/** @return list<string> uids em minúsculas */
	public function uids(): array {
		try {
			$list = $this->config->getValueArray(Application::APP_ID, self::KEY, []);
		} catch (Throwable) {
			// configuração com tipo errado: não pode derrubar o login de todos; o setup check
			// acusa a conta como não protegida
			return [];
		}
		return array_values(array_unique(array_map(static fn ($u) => strtolower((string)$u), $list)));
	}

	/**
	 * Protegida contra **exclusão**: as contas da lista, a conta de serviço (mesmo antes do
	 * `harden`, que só liga o bloqueio de login) e **toda conta dona de uma obra** (obra legada:
	 * excluir o dono apagaria os arquivos da obra; revisão N3 da fase 1, M1).
	 */
	public function isDeletionProtected(string $uid): bool {
		$service = strtolower($this->config->getValueString(Application::APP_ID, 'service_account', 'cde'));
		if (strtolower($uid) === $service || $this->isProtectedUid($uid)) {
			return true;
		}
		try {
			return $this->projects->existsWithOwner($uid);
		} catch (Throwable) {
			// sem conseguir consultar, é mais seguro recusar a exclusão do que apagar arquivos de obra
			return true;
		}
	}

	public function isProtectedUid(string $uid): bool {
		return in_array(strtolower($uid), $this->uids(), true);
	}

	/** Se o nome de login (uid ou e-mail) leva a uma conta protegida. */
	public function isProtectedLogin(string $login): bool {
		if ($this->uids() === []) {
			return false;
		}
		if ($this->isProtectedUid($login)) {
			return true;
		}
		$user = $this->users->get($login);
		if ($user !== null && $this->isProtectedUid($user->getUID())) {
			return true;
		}
		if (str_contains($login, '@')) {
			foreach ($this->users->getByEmail($login) as $byMail) {
				if ($this->isProtectedUid($byMail->getUID())) {
					return true;
				}
			}
		}
		return false;
	}

	public function add(string $uid): void {
		$list = $this->uids();
		if (!in_array(strtolower($uid), $list, true)) {
			$list[] = strtolower($uid);
			$this->config->setValueArray(Application::APP_ID, self::KEY, $list);
		}
	}

	public function remove(string $uid): void {
		$list = array_values(array_diff($this->uids(), [strtolower($uid)]));
		$this->config->setValueArray(Application::APP_ID, self::KEY, $list);
	}
}
