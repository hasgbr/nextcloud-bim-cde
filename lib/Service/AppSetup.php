<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\SetupCheck\ServiceAccountCheck;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IGroupManager;
use OCP\IL10N;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use Throwable;

/**
 * Configuração inicial assistida: faz o que o guia de instalação pedia para digitar no `occ`
 * (conta de serviço, quem cria obras, retenção da lixeira e das versões). Usada pelo passo de
 * instalação, por `occ bimcde:setup` e pela tela Administração › CDE BIM.
 *
 * Regras de segurança:
 *
 * - **Cria** a conta de serviço só se ela **não existir**. Uma conta que já existe pode ser de uma
 *   pessoa: protegê-la tira a senha e bloqueia o login, então isso só acontece quando o administrador
 *   pede ("adotar", `$adopt = true`).
 * - A senha da conta nova é aleatória e **nunca** sai desta classe; logo depois a conta é protegida
 *   (`ServiceAccountHardening`).
 * - A retenção só é alterada quando o valor atual é inseguro e o administrador pede.
 */
class AppSetup {
	/** Valor recomendado para `trashbin_retention_obligation` e `versions_retention_obligation`. */
	public const RECOMMENDED_RETENTION = '90, 365';

	/** Chave de configuração: `0` desliga a criação automática da conta ao ativar o app. */
	public const KEY_AUTO_PROVISION = 'auto_provision';

	/** @var array<string, string> chave do `config.php` → nome mostrado ao administrador */
	private const RETENTION_KEYS = [
		'trashbin_retention_obligation' => 'trash bin',
		'versions_retention_obligation' => 'versions',
	];

	public function __construct(
		private readonly ServiceAccount $account,
		private readonly ServiceAccountHardening $hardening,
		private readonly ProjectCreators $creators,
		private readonly IUserManager $users,
		private readonly IGroupManager $groups,
		private readonly IAppConfig $appConfig,
		private readonly IConfig $config,
		private readonly ISecureRandom $random,
		private readonly AuditService $audit,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Situação de cada item da configuração inicial.
	 *
	 * Estados: `ok` (nada a fazer), `todo` (falta fazer; o app consegue fazer), `attention` (precisa
	 * de uma decisão do administrador) e `info` (só informação).
	 *
	 * @return array{
	 *   ready: bool,
	 *   serviceAccount: array{uid: string, state: string, detail: string, canCreate: bool, canAdopt: bool},
	 *   creators: array{state: string, groups: list<array{id: string, name: string}>},
	 *   retention: array{state: string, values: array<string, string>, recommended: string, writable: bool}
	 * }
	 */
	public function status(): array {
		$account = $this->accountStatus();
		$creators = $this->creatorsStatus();
		$retention = $this->retentionStatus();
		return [
			'ready' => $account['state'] === 'ok' && $retention['state'] === 'ok',
			'serviceAccount' => $account,
			'creators' => $creators,
			'retention' => $retention,
		];
	}

	/**
	 * Cria a conta de serviço (se não existir) e a protege. Com `$adopt`, protege também uma conta que
	 * já existe (tira a senha e bloqueia o login: use só se ela é a conta de serviço).
	 *
	 * @return 'created'|'protected'|'already_ok'
	 * @throws ProjectException se a conta existe e `$adopt` é falso, ou se a criação falhar
	 */
	public function provisionAccount(string $actor, bool $adopt = false): string {
		$uid = $this->account->uid();
		$existing = $this->users->get($uid);
		if ($existing === null) {
			$this->createAccount($uid);
			$this->hardening->harden($uid, $actor);
			$this->audit->log(null, $actor, 'setup.account_created', 'user', $uid);
			return 'created';
		}
		if ($this->hardening->status($existing) === 'ok') {
			return 'already_ok';
		}
		if (!$adopt) {
			throw new ProjectException($this->l->t('The account "%s" already exists and may belong to a person. Protecting it removes its password and blocks its login. Confirm that it is the service account to continue.', [$uid]), ProjectException::INVALID);
		}
		$this->hardening->harden($uid, $actor);
		return 'protected';
	}

	/**
	 * Define os grupos que podem criar obras (além dos administradores do Nextcloud).
	 *
	 * @param list<string> $groupIds
	 * @return list<string> ids gravados
	 * @throws ProjectException se algum grupo não existir
	 */
	public function setCreators(array $groupIds, string $actor): array {
		$clean = [];
		foreach ($groupIds as $id) {
			$id = trim($id);
			if ($id === '' || in_array($id, $clean, true)) {
				continue;
			}
			if (!$this->groups->groupExists($id)) {
				throw new ProjectException($this->l->t('The group "%s" does not exist.', [$id]), ProjectException::NOT_FOUND);
			}
			$clean[] = $id;
		}
		$this->appConfig->setValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, $clean);
		$this->audit->log(null, $actor, 'setup.creators_set', null, null, ['groups' => $clean]);
		return $clean;
	}

	/**
	 * Troca a retenção insegura da lixeira e das versões por {@see self::RECOMMENDED_RETENTION}. Só
	 * mexe nas chaves cujo valor atual é curto demais ou deixa o Nextcloud apagar por falta de espaço.
	 *
	 * @return list<string> chaves alteradas
	 * @throws ProjectException se o `config.php` não puder ser gravado
	 */
	public function applyRetention(string $actor): array {
		$changed = [];
		foreach (array_keys(self::RETENTION_KEYS) as $key) {
			$value = $this->config->getSystemValueString($key, 'auto');
			if (!self::retentionNeedsChange($value)) {
				continue;
			}
			try {
				$this->config->setSystemValue($key, self::RECOMMENDED_RETENTION);
			} catch (Throwable $e) {
				throw new ProjectException($this->l->t('The Nextcloud configuration could not be written: %s', [$e->getMessage()]), ProjectException::FAILED, $e);
			}
			$changed[] = $key;
		}
		if ($changed !== []) {
			$this->audit->log(null, $actor, 'setup.retention_set', null, null, ['keys' => $changed, 'value' => self::RECOMMENDED_RETENTION]);
		}
		return $changed;
	}

	/** Verdadeiro se o valor deixa o Nextcloud apagar cedo ou por falta de espaço. */
	public static function retentionNeedsChange(string $value): bool {
		return ServiceAccountCheck::retentionTooShort($value) || ServiceAccountCheck::retentionPurgesForSpace($value);
	}

	/**
	 * Passo de instalação: cria e protege a conta de serviço **nova**. Não faz nada (e não lança) se a
	 * criação automática estiver desligada, se a conta já existir ou se o administrador já escolheu
	 * outro uid.
	 */
	public function provisionOnInstall(): void {
		try {
			if (!$this->appConfig->getValueBool(Application::APP_ID, self::KEY_AUTO_PROVISION, true)) {
				return;
			}
			if ($this->users->get($this->account->uid()) !== null) {
				return;
			}
			$this->provisionAccount('install');
		} catch (Throwable) {
			// a instalação do app nunca falha por isto: o setup check e a tela de administração mostram o que falta
		}
	}

	/** @return array{uid: string, state: string, detail: string, canCreate: bool, canAdopt: bool} */
	private function accountStatus(): array {
		$uid = $this->account->uid();
		$user = $this->users->get($uid);
		if ($user === null) {
			return ['uid' => $uid, 'state' => 'todo', 'detail' => 'missing', 'canCreate' => true, 'canAdopt' => false];
		}
		if ($user->getBackendClassName() !== 'Database') {
			return ['uid' => $uid, 'state' => 'attention', 'detail' => 'not_local', 'canCreate' => false, 'canAdopt' => false];
		}
		$state = $this->hardening->status($user);
		return match ($state) {
			'ok' => ['uid' => $uid, 'state' => 'ok', 'detail' => 'ok', 'canCreate' => false, 'canAdopt' => false],
			'password_changed', 'login_after' => ['uid' => $uid, 'state' => 'attention', 'detail' => $state, 'canCreate' => false, 'canAdopt' => true],
			default => ['uid' => $uid, 'state' => 'todo', 'detail' => $state, 'canCreate' => false, 'canAdopt' => true],
		};
	}

	/** @return array{state: string, groups: list<array{id: string, name: string}>} */
	private function creatorsStatus(): array {
		try {
			$ids = array_map('strval', $this->appConfig->getValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, []));
		} catch (Throwable) {
			$ids = [];
		}
		$groups = [];
		foreach ($ids as $id) {
			$group = $this->groups->get($id);
			$groups[] = ['id' => $id, 'name' => $group?->getDisplayName() ?? $id];
		}
		// administradores do Nextcloud sempre podem criar obras: sem grupos é só uma informação
		return ['state' => $groups === [] ? 'info' : 'ok', 'groups' => $groups];
	}

	/** @return array{state: string, values: array<string, string>, recommended: string, writable: bool} */
	private function retentionStatus(): array {
		$values = [];
		$needs = false;
		foreach (array_keys(self::RETENTION_KEYS) as $key) {
			$values[$key] = $this->config->getSystemValueString($key, 'auto');
			$needs = $needs || self::retentionNeedsChange($values[$key]);
		}
		return [
			'state' => $needs ? 'todo' : 'ok',
			'values' => $values,
			'recommended' => self::RECOMMENDED_RETENTION,
			'writable' => $this->configWritable(),
		];
	}

	/** O `config.php` pode ser gravado? (`config_is_read_only` é a única chave pública que diz o contrário.) */
	private function configWritable(): bool {
		return !$this->config->getSystemValueBool('config_is_read_only', false);
	}

	/** @throws ProjectException */
	private function createAccount(string $uid): void {
		$password = $this->random->generate(64, ISecureRandom::CHAR_ALPHANUMERIC . ISecureRandom::CHAR_SYMBOLS);
		try {
			$user = $this->users->createUser($uid, $password);
			if ($user === false) {
				throw new ProjectException($this->l->t('The service account "%s" could not be created.', [$uid]), ProjectException::FAILED);
			}
			$user->setDisplayName('CDE BIM service account');
		} catch (ProjectException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw new ProjectException($this->l->t('The service account "%s" could not be created: %s', [$uid, $e->getMessage()]), ProjectException::FAILED, $e);
		} finally {
			unset($password);
		}
	}
}
