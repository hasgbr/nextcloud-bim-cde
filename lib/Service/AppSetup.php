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
use OCP\IUser;
use OCP\IUserManager;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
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

	/** Chave de configuração: uid da conta que o próprio app criou (sem login até hoje), para dispensar a confirmação de "adotar" se a proteção falhar no meio. */
	public const KEY_PROVISIONED = 'provisioned_account';

	/** Teto de grupos em `project_creators`. */
	public const MAX_CREATOR_GROUPS = 50;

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
		private readonly LoggerInterface $logger,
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
			// registrado antes da proteção: se ela falhar, a conta (sem login algum) ainda é reconhecida como do app
			$this->appConfig->setValueString(Application::APP_ID, self::KEY_PROVISIONED, $uid);
			try {
				$this->hardening->harden($uid, $actor);
			} catch (Throwable $e) {
				throw new ProjectException($this->l->t('The service account "%s" was created, but it could not be protected: %s. Run the setup again.', [$uid, $e->getMessage()]), ProjectException::FAILED, $e);
			}
			$this->audit->log(null, $actor, 'setup.account_created', 'user', $uid);
			return 'created';
		}
		$before = $this->hardening->status($existing);
		if ($before === 'ok') {
			return 'already_ok';
		}
		if (!$adopt && !$this->createdByApp($existing)) {
			throw new ProjectException($this->l->t('The account "%s" already exists and may belong to a person. Protecting it removes its password and blocks its login. Confirm that it is the service account to continue.', [$uid]), ProjectException::INVALID);
		}
		$this->hardening->harden($uid, $actor);
		$this->audit->log(null, $actor, 'setup.account_adopted', 'user', $uid, ['before' => $before, 'created_by_app' => $this->createdByApp($existing)]);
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
		if (count($groupIds) > self::MAX_CREATOR_GROUPS) {
			throw new ProjectException($this->l->t('At most %d groups are allowed.', [self::MAX_CREATOR_GROUPS]), ProjectException::INVALID);
		}
		try {
			$current = array_map('strval', $this->appConfig->getValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, []));
		} catch (Throwable) {
			$current = [];
		}
		$clean = [];
		foreach ($groupIds as $id) {
			$id = trim($id);
			if ($id === '' || in_array($id, $clean, true)) {
				continue;
			}
			// os grupos `bimcde-*` são montados a partir das participações das obras, que os administradores
			// de cada obra controlam: quem cria obras não pode depender deles
			if (str_starts_with($id, ManagedGroups::PREFIX)) {
				throw new ProjectException($this->l->t('The group "%s" is managed by the app and cannot be used here.', [$id]), ProjectException::INVALID);
			}
			if (!$this->groups->groupExists($id)) {
				if (in_array($id, $current, true)) {
					continue; // grupo excluído que ainda constava: sai da lista
				}
				throw new ProjectException($this->l->t('The group "%s" does not exist.', [$id]), ProjectException::NOT_FOUND);
			}
			$clean[] = $id;
		}
		$this->appConfig->setValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, $clean);
		$this->audit->log(null, $actor, 'setup.creators_set', null, null, ['groups' => $clean, 'before' => $current]);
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
		$before = [];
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
			// o valor pode vir de outro arquivo de configuração ou de uma variável de ambiente, que vencem o config.php
			if ($this->config->getSystemValueString($key, 'auto') !== self::RECOMMENDED_RETENTION) {
				throw new ProjectException($this->l->t('The value of "%s" is defined somewhere else (another configuration file or an environment variable) and was not changed. Change it there.', [$key]), ProjectException::FAILED);
			}
			$changed[] = $key;
			$before[$key] = $value;
		}
		if ($changed !== []) {
			$this->audit->log(null, $actor, 'setup.retention_set', null, null, ['keys' => $changed, 'before' => $before, 'value' => self::RECOMMENDED_RETENTION]);
		}
		return $changed;
	}

	/**
	 * Verdadeiro se o valor deixa o Nextcloud apagar cedo ou por falta de espaço, ou se não é um valor
	 * que o Nextcloud entenda (aí ele o lê como 0 dia).
	 */
	public static function retentionNeedsChange(string $value): bool {
		if ($value === 'disabled') {
			return false;
		}
		$parts = array_map('trim', explode(',', $value));
		if (count($parts) > 2) {
			return true;
		}
		foreach ($parts as $part) {
			if ($part !== 'auto' && !ctype_digit($part)) {
				return true;
			}
		}
		return ServiceAccountCheck::retentionTooShort($value) || ServiceAccountCheck::retentionPurgesForSpace($value);
	}

	/**
	 * Passo de instalação: cria e protege a conta de serviço **nova**. Não faz nada (e não lança) se a
	 * criação automática estiver desligada, se a conta já existir ou se o administrador já escolheu
	 * outro uid.
	 *
	 * @return string|null mensagem de aviso se a criação ou a proteção falhou (para o terminal de quem ativa o app)
	 */
	public function provisionOnInstall(): ?string {
		try {
			if (!$this->appConfig->getValueBool(Application::APP_ID, self::KEY_AUTO_PROVISION, true)) {
				return null;
			}
			if ($this->users->get($this->account->uid()) !== null) {
				return null;
			}
			$this->provisionAccount('install');
		} catch (Throwable $e) {
			// a instalação do app nunca falha por isto: o setup check e a tela de administração mostram o que falta
			$this->logger->warning('bimcde: the service account could not be created or protected on install', ['exception' => $e]);
			return $this->l->t('The service account could not be set up automatically: %s. Open Administration › CDE BIM or run: occ bimcde:setup', [$e->getMessage()]);
		}
		return null;
	}

	/** A conta foi criada pelo próprio app e ninguém entrou nela? Então não é "de uma pessoa". */
	private function createdByApp(IUser $user): bool {
		$uid = $this->appConfig->getValueString(Application::APP_ID, self::KEY_PROVISIONED, '');
		return $uid !== '' && strtolower($uid) === strtolower($user->getUID()) && $user->getLastLogin() === 0;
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
		if ($state === 'not_protected' && $this->createdByApp($user)) {
			// criada pelo app e sem proteção (a proteção falhou no meio): basta rodar de novo, sem "adotar"
			return ['uid' => $uid, 'state' => 'todo', 'detail' => 'unprotected_created', 'canCreate' => true, 'canAdopt' => false];
		}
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
