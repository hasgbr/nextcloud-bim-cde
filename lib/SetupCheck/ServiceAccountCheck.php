<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\SetupCheck;

use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\AclService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Service\ServiceAccountHardening;
use OCP\App\IAppManager;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;
use Throwable;

/**
 * Verificação em Administração › Visão geral: a conta de serviço que guarda os arquivos das
 * obras (R-01, R-02, R-03, R-11). Só lê; nunca altera a conta.
 *
 * Erros: a conta não existe ou está desativada, a senha foi redefinida ou houve login depois da
 * proteção, não é local, está num grupo excluído de compartilhar (o app
 * não conseguiria criar shares), versões ou lixeira desabilitadas.
 * Avisos: cota limitada, expiração agressiva de lixeira ou versões e máscara de storage ligada
 * (fail-open se o app for desabilitado).
 */
class ServiceAccountCheck implements ISetupCheck {
	/** Retenção máxima mínima recomendada, em dias, para lixeira e versões (R-03). */
	private const MIN_RETENTION_DAYS = 30;

	public function __construct(
		private readonly ServiceAccount $account,
		private readonly IGroupManager $groups,
		private readonly IAppManager $apps,
		private readonly IAppConfig $appConfig,
		private readonly IConfig $config,
		private readonly ProjectMapper $projects,
		private readonly AclService $acl,
		private readonly ServiceAccountHardening $hardening,
		private readonly IL10N $l,
	) {
	}

	public function getCategory(): string {
		return 'security';
	}

	public function getName(): string {
		return $this->l->t('CDE BIM: service account and data retention');
	}

	public function run(): SetupResult {
		$errors = [];
		$warnings = [];
		$uid = $this->account->uid();
		try {
			$user = $this->account->user();
		} catch (Throwable) {
			return SetupResult::error($this->l->t('The service account "%s" does not exist. Create it before creating projects.', [$uid]));
		}

		if ($user->getBackendClassName() !== 'Database') {
			$errors[] = $this->l->t('The service account "%s" must be a local account (backend "Database"), not %s.', [$uid, $user->getBackendClassName()]);
		}
		if (!$user->isEnabled()) {
			$errors[] = $this->l->t('The service account "%s" is disabled: the projects become inaccessible. Never disable it; block its login instead (occ bimcde:service-account:harden).', [$uid]);
		}
		switch ($this->hardening->status($user)) {
			case 'not_protected':
				$warnings[] = $this->l->t('The login of the service account "%s" is not blocked. Run: occ bimcde:service-account:harden', [$uid]);
				break;
			case 'no_baseline':
				$warnings[] = $this->l->t('The service account "%s" is protected, but without the baseline to detect a password reset. Run again: occ bimcde:service-account:harden', [$uid]);
				break;
			case 'password_changed':
				$errors[] = $this->l->t('The password of the service account "%s" was changed after the protection, so someone may know it. Run again: occ bimcde:service-account:harden', [$uid]);
				break;
			case 'login_after':
				$errors[] = $this->l->t('The service account "%s" signed in after the protection. Investigate and run again: occ bimcde:service-account:harden', [$uid]);
				break;
		}
		if ($this->apps->isEnabledForAnyone('app_api')) {
			$warnings[] = $this->l->t('The app "AppAPI" is enabled: external apps can act as any user, including the service account, without going through the login block.');
		}
		if ($this->excludedFromSharing($uid)) {
			$errors[] = $this->l->t('The service account "%s" belongs to a group excluded from sharing: the app cannot create the project shares.', [$uid]);
		}
		foreach (['files_versions', 'files_trashbin'] as $app) {
			if (!$this->apps->isEnabledForAnyone($app)) {
				$errors[] = $this->l->t('The app "%s" is disabled: deleted and overwritten files of the projects cannot be recovered.', [$app]);
			}
		}
		if ($user->getQuota() !== 'none') {
			$warnings[] = $this->l->t('The service account "%s" has a quota (%s): the projects stop accepting files when it fills up. Use unlimited.', [$uid, $user->getQuota()]);
		}
		foreach (['trashbin_retention_obligation' => 'trash bin', 'versions_retention_obligation' => 'versions'] as $key => $what) {
			$value = $this->config->getSystemValueString($key, 'auto');
			if (self::retentionTooShort($value)) {
				$warnings[] = $what === 'trash bin'
					? $this->l->t('The trash bin retention (%s) removes deleted files in less than %d days.', [$value, self::MIN_RETENTION_DAYS])
					: $this->l->t('The versions retention (%s) removes old versions in less than %d days.', [$value, self::MIN_RETENTION_DAYS]);
			}
		}
		try {
			foreach ($this->projects->findByMode('legacy') as $project) {
				if ($this->acl->isEnabled($project)) {
					$warnings[] = $this->l->t('The storage mask is enabled in at least one legacy project. If the app is disabled (for example by a Nextcloud upgrade), the restrictions stop applying. Update the app before the server and migrate the legacy projects.');
					break;
				}
			}
		} catch (Throwable) {
			// banco sem a tabela (instalação em andamento): nada a avisar
		}

		if ($errors !== []) {
			return SetupResult::error(implode("\n", array_merge($errors, $warnings)));
		}
		if ($warnings !== []) {
			return SetupResult::warning(implode("\n", $warnings));
		}
		return SetupResult::success($this->l->t('The service account "%s" is set up correctly.', [$uid]));
	}

	/**
	 * Se a obrigação de retenção `"min, max"` expira antes do mínimo recomendado.
	 * Formatos do Nextcloud: `auto`, `D1, D2`, `D1, auto`, `auto, D2`, `disabled`.
	 */
	public static function retentionTooShort(string $value): bool {
		if ($value === 'auto' || $value === 'disabled') {
			return false;
		}
		$parts = array_map('trim', explode(',', $value));
		$max = $parts[1] ?? $parts[0];
		return ctype_digit($max) && (int)$max < self::MIN_RETENTION_DAYS;
	}

	/** Se a conta está em um grupo que o admin excluiu de compartilhar. */
	private function excludedFromSharing(string $uid): bool {
		if ($this->appConfig->getValueString('core', 'shareapi_exclude_groups', 'no') !== 'yes') {
			return false;
		}
		$list = json_decode($this->appConfig->getValueString('core', 'shareapi_exclude_groups_list', '[]'), true);
		if (!is_array($list)) {
			return false;
		}
		$user = $this->account->user();
		return array_intersect($list, $this->groups->getUserGroupIds($user)) !== [];
	}
}
