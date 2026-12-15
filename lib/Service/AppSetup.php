<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\ProjectMapper;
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

	/**
	 * Chave de configuração: uid padrão que já pertencia a outra conta quando o app escolheu um uid
	 * alternativo (plano B, P.2). Mostrado ao administrador, que pode preferir adotar a conta existente.
	 */
	public const KEY_FALLBACK_FROM = 'service_account_fallback_from';

	/** Quantos uids alternativos tentar (`<uid>-bim`, `<uid>-bim-2`, …) antes de desistir. */
	public const MAX_ALTERNATIVES = 20;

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
		private readonly ProjectMapper $projects,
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
	 *   serviceAccount: array{uid: string, state: string, detail: string, canCreate: bool, canAdopt: bool, canUseAlternative: bool, fallbackFrom: ?string, canUseExisting: bool},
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
	 * Passo de instalação: cria e protege a conta de serviço **nova**. Nunca lança.
	 *
	 * - criação automática desligada (`auto_provision=0`): nada;
	 * - a conta não existe: cria e protege;
	 * - a conta existe e o app a criou (a proteção falhou no meio): protege de novo;
	 * - a conta existe, é de outra pessoa e o administrador **não** escolheu o uid: plano B (P.2), cria
	 *   e protege uma conta com uid livre (`cde-bim`, `cde-bim-2`…) e grava esse uid em `service_account`,
	 *   sem tocar na existente; só se nenhuma obra tiver a conta padrão como dona;
	 * - nos demais casos (uid configurado pelo administrador, conta já protegida): nada.
	 *
	 * @return string|null mensagem para o terminal de quem ativa o app (aviso de falha ou do uid alternativo)
	 */
	public function provisionOnInstall(): ?string {
		try {
			$uid = $this->account->uid();
			$user = $this->users->get($uid);
			$decision = self::installDecision(
				$this->appConfig->getValueBool(Application::APP_ID, self::KEY_AUTO_PROVISION, true),
				$this->appConfig->hasKey(Application::APP_ID, 'service_account'),
				$user === null ? null : $this->hardening->status($user),
				$user !== null && $this->createdByApp($user),
				$this->projects->existsWithOwner($uid),
			);
			if ($decision === 'create' || $decision === 'resume') {
				$this->provisionAccount('install');
			} elseif ($decision === 'fallback') {
				$chosen = $this->provisionAlternative('install');
				return $this->l->t('The account "%1$s" already exists and was not created by the app, so it was left untouched. The app created and protected the service account "%2$s" instead. To use "%1$s" anyway, open Administration › CDE BIM.', [$uid, $chosen]);
			}
		} catch (Throwable $e) {
			// a instalação do app nunca falha por isto: o setup check e a tela de administração mostram o que falta
			$this->logger->warning('bimcde: the service account could not be created or protected on install', ['exception' => $e]);
			return $this->l->t('The service account could not be set up automatically: %s. Open Administration › CDE BIM or run: occ bimcde:setup', [$e->getMessage()]);
		}
		return null;
	}

	/**
	 * Decisão do passo de instalação (pura, para testar cada combinação).
	 *
	 * @param bool $auto `auto_provision`
	 * @param bool $configured o administrador gravou `service_account`
	 * @param ?string $state estado da proteção da conta (`ServiceAccountHardening::status`), null se não existe
	 * @param bool $createdByApp a conta foi criada pelo app e ninguém entrou nela
	 * @param bool $hasProjects alguma obra tem essa conta como dona
	 * @return 'skip'|'create'|'resume'|'fallback'
	 */
	public static function installDecision(bool $auto, bool $configured, ?string $state, bool $createdByApp, bool $hasProjects): string {
		if (!$auto) {
			return 'skip';
		}
		if ($state === null) {
			return 'create';
		}
		if ($createdByApp) {
			return $state === 'ok' ? 'skip' : 'resume';
		}
		if ($configured || $hasProjects || $state === 'ok') {
			return 'skip';
		}
		return 'fallback';
	}

	/**
	 * Plano B (P.2): a conta configurada existe e não é do app, então cria e protege outra, com o
	 * primeiro uid livre entre `<uid>-bim`, `<uid>-bim-2`… e passa a usá-la. A conta existente não é
	 * tocada. Recusa se alguma obra já tem a conta atual como dona (trocar perderia os arquivos).
	 *
	 * @return string uid escolhido
	 * @throws ProjectException INVALID (não se aplica), CONFLICT (há obras) ou FAILED (nenhum uid livre, criação)
	 */
	public function provisionAlternative(string $actor): string {
		$taken = $this->account->uid();
		$existing = $this->users->get($taken);
		if ($existing === null) {
			throw new ProjectException($this->l->t('The account "%s" does not exist: create it instead of choosing another one.', [$taken]), ProjectException::INVALID);
		}
		if ($this->createdByApp($existing) || $this->hardening->status($existing) === 'ok') {
			throw new ProjectException($this->l->t('The account "%s" is already the service account of the app.', [$taken]), ProjectException::INVALID);
		}
		if ($this->projects->existsWithOwner($taken)) {
			throw new ProjectException($this->l->t('Projects already store their files in the account "%s": the service account cannot be changed.', [$taken]), ProjectException::CONFLICT);
		}
		$chosen = null;
		foreach (self::alternativeUids($taken) as $candidate) {
			if (!$this->users->userExists($candidate)) {
				$chosen = $candidate;
				break;
			}
		}
		if ($chosen === null) {
			throw new ProjectException($this->l->t('No free account name was found for the service account (tried "%s" and %d more). Choose one with: occ config:app:set bimcde service_account --value=<uid>', [$taken . '-bim', self::MAX_ALTERNATIVES - 1]), ProjectException::FAILED);
		}
		$this->appConfig->setValueString(Application::APP_ID, 'service_account', $chosen);
		$this->appConfig->setValueString(Application::APP_ID, self::KEY_FALLBACK_FROM, $taken);
		$this->audit->log(null, $actor, 'setup.account_fallback', 'user', $chosen, ['taken' => $taken]);
		$this->provisionAccount($actor);
		return $chosen;
	}

	/**
	 * Volta do plano B: usa a conta original (a que já existia) como conta de serviço e a protege (tira a
	 * senha e bloqueia o login). Só enquanto nenhuma obra guardar arquivos na conta alternativa. A conta
	 * alternativa continua existindo e protegida; para excluí-la, ver o guia (destrava em duas etapas).
	 *
	 * @return string uid que passou a ser usado
	 * @throws ProjectException INVALID (sem plano B), CONFLICT (há obras) ou NOT_FOUND
	 */
	public function useExistingAccount(string $actor): string {
		$original = $this->appConfig->getValueString(Application::APP_ID, self::KEY_FALLBACK_FROM, '');
		$current = $this->account->uid();
		if ($original === '') {
			throw new ProjectException($this->l->t('The app did not choose an alternative service account.'), ProjectException::INVALID);
		}
		if ($this->projects->existsWithOwner($current)) {
			throw new ProjectException($this->l->t('Projects already store their files in the account "%s": the service account cannot be changed.', [$current]), ProjectException::CONFLICT);
		}
		if ($this->users->get($original) === null) {
			throw new ProjectException($this->l->t('The account "%s" does not exist.', [$original]), ProjectException::NOT_FOUND);
		}
		$this->appConfig->setValueString(Application::APP_ID, 'service_account', $original);
		$this->appConfig->deleteKey(Application::APP_ID, self::KEY_FALLBACK_FROM);
		$this->hardening->harden($original, $actor);
		$this->audit->log(null, $actor, 'setup.account_reverted', 'user', $original, ['alternative' => $current]);
		return $original;
	}

	/** @return list<string> uids alternativos, na ordem em que são tentados */
	public static function alternativeUids(string $taken): array {
		$out = [$taken . '-bim'];
		for ($i = 2; $i <= self::MAX_ALTERNATIVES; $i++) {
			$out[] = $taken . '-bim-' . $i;
		}
		return $out;
	}

	/** A conta foi criada pelo próprio app e ninguém entrou nela? Então não é "de uma pessoa". */
	private function createdByApp(IUser $user): bool {
		$uid = $this->appConfig->getValueString(Application::APP_ID, self::KEY_PROVISIONED, '');
		return $uid !== '' && strtolower($uid) === strtolower($user->getUID()) && $user->getLastLogin() === 0;
	}

	/** @return array{uid: string, state: string, detail: string, canCreate: bool, canAdopt: bool, canUseAlternative: bool, fallbackFrom: ?string, canUseExisting: bool} */
	private function accountStatus(): array {
		$base = $this->baseAccountStatus();
		$uid = $base['uid'];
		$user = $this->users->get($uid);
		$hasProjects = $this->projects->existsWithOwner($uid);
		$fallback = $this->appConfig->getValueString(Application::APP_ID, self::KEY_FALLBACK_FROM, '');
		$base['canUseAlternative'] = $user !== null && $base['state'] !== 'ok' && !$base['canCreate'] && !$hasProjects;
		$base['fallbackFrom'] = $fallback === '' ? null : $fallback;
		$base['canUseExisting'] = $fallback !== '' && !$hasProjects && $this->users->userExists($fallback);
		return $base;
	}

	/** @return array{uid: string, state: string, detail: string, canCreate: bool, canAdopt: bool} */
	private function baseAccountStatus(): array {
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
