<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Migration\ProvisionServiceAccount;
use OCA\BimCde\Service\AppSetup;
use OCA\BimCde\Service\ProjectCreators;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ServiceAccountHardening;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUserManager;
use OCP\Migration\IOutput;
use OCP\Server;

/**
 * Instalação assistida: a conta de serviço é criada e protegida sem `occ`, só quando não existe; uma
 * conta que já existe só é protegida com confirmação; a API é só de administradores do Nextcloud.
 * Usa contas temporárias apontadas em `service_account` (a conta `cde` do ambiente nunca é alterada)
 * e restaura a configuração. Os testes chamam os serviços direto: a configuração do app fica em cache
 * no Apache por alguns segundos, e o que se quer provar aqui é a lógica.
 */
class SetupApiTest extends BcfApiTestCase {
	private string $previousAccount = 'cde';
	/** @var list<string> */
	private array $tmpUsers = [];
	/** @var array<string, string|null> */
	private array $savedSystem = [];
	private bool $hadCreators = false;
	/** @var list<mixed> */
	private array $previousCreators = [];

	protected function setUp(): void {
		$cfg = Server::get(IAppConfig::class);
		$this->previousAccount = $cfg->getValueString(Application::APP_ID, 'service_account', 'cde');
		$this->hadCreators = $cfg->hasKey(Application::APP_ID, ProjectCreators::CONFIG_KEY);
		$this->previousCreators = $cfg->getValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, []);
		foreach (['trashbin_retention_obligation', 'versions_retention_obligation'] as $k) {
			$sys = Server::get(IConfig::class);
			$this->savedSystem[$k] = $sys->getSystemValue($k, null);
		}
	}

	protected function tearDown(): void {
		$cfg = Server::get(IAppConfig::class);
		$cfg->setValueString(Application::APP_ID, 'service_account', $this->previousAccount);
		$cfg->deleteKey(Application::APP_ID, AppSetup::KEY_AUTO_PROVISION);
		$cfg->deleteKey(Application::APP_ID, AppSetup::KEY_FALLBACK_FROM);
		if ($this->hadCreators) {
			$cfg->setValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, $this->previousCreators);
		} else {
			$cfg->deleteKey(Application::APP_ID, ProjectCreators::CONFIG_KEY);
		}
		$sys = Server::get(IConfig::class);
		foreach ($this->savedSystem as $k => $v) {
			$v === null ? $sys->deleteSystemValue($k) : $sys->setSystemValue($k, $v);
		}
		foreach ($this->tmpUsers as $uid) {
			// sai da lista de contas protegidas antes de excluir (a trava de exclusão vale para elas)
			Server::get(ProtectedAccounts::class)->remove($uid);
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
		parent::tearDown();
	}

	private function useAccount(string $suffix = ''): string {
		$uid = 'bimcdesu' . bin2hex(random_bytes(3)) . $suffix;
		$this->tmpUsers[] = $uid;
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', $uid);
		return $uid;
	}

	private function svc(): AppSetup {
		return Server::get(AppSetup::class);
	}

	public function testAMissingAccountIsCreatedProtectedAndNeverGetsALogin(): void {
		$uid = $this->useAccount();
		$status = $this->svc()->status();
		self::assertSame('todo', $status['serviceAccount']['state']);
		self::assertTrue($status['serviceAccount']['canCreate']);

		self::assertSame('created', $this->svc()->provisionAccount('test'));

		$user = Server::get(IUserManager::class)->get($uid);
		self::assertNotNull($user);
		self::assertSame('Database', $user->getBackendClassName());
		self::assertSame('ok', Server::get(ServiceAccountHardening::class)->status($user));
		self::assertSame('ok', $this->svc()->status()['serviceAccount']['state']);
		// a conta não guarda e-mail e a senha ficou descartada (a anterior não valida)
		self::assertSame('', (string)$user->getSystemEMailAddress());
		self::assertSame('already_ok', $this->svc()->provisionAccount('test'));
	}

	public function testAnExistingAccountIsOnlyProtectedWhenTheAdminConfirms(): void {
		$uid = $this->useAccount();
		$users = Server::get(IUserManager::class);
		$pass = bin2hex(random_bytes(16)) . 'Aa1!';
		self::assertNotFalse($users->createUser($uid, $pass));

		$status = $this->svc()->status()['serviceAccount'];
		self::assertSame('todo', $status['state']);
		self::assertFalse($status['canCreate']);
		self::assertTrue($status['canAdopt']);

		try {
			$this->svc()->provisionAccount('test');
			self::fail('uma conta existente não pode ser protegida sem confirmação');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::INVALID, $e->getCode());
		}
		// continua com a senha original: nada foi tocado
		self::assertNotFalse($users->checkPassword($uid, $pass));

		self::assertSame('protected', $this->svc()->provisionAccount('test', true));
		self::assertFalse($users->checkPassword($uid, $pass));
		self::assertSame('ok', $this->svc()->status()['serviceAccount']['state']);
	}

	public function testTheInstallStepCreatesTheAccountOnlyWhenItIsMissingAndNeverThrows(): void {
		$uid = $this->useAccount();
		$output = $this->createMock(IOutput::class);
		$step = Server::get(ProvisionServiceAccount::class);

		Server::get(IAppConfig::class)->setValueBool(Application::APP_ID, AppSetup::KEY_AUTO_PROVISION, false);
		$step->run($output);
		self::assertNull(Server::get(IUserManager::class)->get($uid), 'criação automática desligada');

		Server::get(IAppConfig::class)->deleteKey(Application::APP_ID, AppSetup::KEY_AUTO_PROVISION);
		$step->run($output);
		$user = Server::get(IUserManager::class)->get($uid);
		self::assertNotNull($user);
		self::assertSame('ok', Server::get(ServiceAccountHardening::class)->status($user));

		// repetir não muda nada nem lança
		$step->run($output);
		self::assertNotNull(Server::get(IUserManager::class)->get($uid));
	}

	public function testTheInstallStepLeavesAnExistingAccountAlone(): void {
		$uid = $this->useAccount();
		$users = Server::get(IUserManager::class);
		$pass = bin2hex(random_bytes(16)) . 'Aa1!';
		self::assertNotFalse($users->createUser($uid, $pass));
		Server::get(ProvisionServiceAccount::class)->run($this->createMock(IOutput::class));
		self::assertNotFalse($users->checkPassword($uid, $pass), 'a conta de uma pessoa não pode perder a senha');
	}

	/** P.2: a conta de uma pessoa nunca é tocada; o app cria e passa a usar `<uid>-bim`. */
	public function testAPersonsAccountIsLeftAloneAndAnAlternativeIsCreated(): void {
		$uid = $this->useAccount();
		$this->tmpUsers[] = $uid . '-bim';
		$users = Server::get(IUserManager::class);
		$pass = bin2hex(random_bytes(16)) . 'Aa1!';
		self::assertNotFalse($users->createUser($uid, $pass));
		self::assertTrue($this->svc()->status()['serviceAccount']['canUseAlternative']);

		self::assertSame($uid . '-bim', $this->svc()->provisionAlternative('test'));

		self::assertNotFalse($users->checkPassword($uid, $pass), 'a conta existente continua com a senha');
		$cfg = Server::get(IAppConfig::class);
		self::assertSame($uid . '-bim', $cfg->getValueString(Application::APP_ID, 'service_account', ''));
		$status = $this->svc()->status()['serviceAccount'];
		self::assertSame(['ok', $uid, true, false], [$status['state'], $status['fallbackFrom'], $status['canUseExisting'], $status['canUseAlternative']]);
		$alt = $users->get($uid . '-bim');
		self::assertNotNull($alt);
		self::assertSame('ok', Server::get(ServiceAccountHardening::class)->status($alt));
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('action')->from('bimcde_audit')
			->where($qb->expr()->eq('object_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($uid . '-bim')));
		self::assertContains('setup.account_fallback', array_map('strval', $qb->executeQuery()->fetchFirstColumn()));

		// o administrador prefere a conta original: ela é protegida e volta a ser usada
		self::assertSame($uid, $this->svc()->useExistingAccount('test'));
		self::assertFalse($users->checkPassword($uid, $pass));
		self::assertSame($uid, $cfg->getValueString(Application::APP_ID, 'service_account', ''));
		$status = $this->svc()->status()['serviceAccount'];
		self::assertSame(['ok', null], [$status['state'], $status['fallbackFrom']]);
	}

	public function testTheNextFreeAlternativeIsUsedWhenTheFirstIsTaken(): void {
		$uid = $this->useAccount();
		$this->tmpUsers[] = $uid . '-bim';
		$this->tmpUsers[] = $uid . '-bim-2';
		$users = Server::get(IUserManager::class);
		$pass = bin2hex(random_bytes(16)) . 'Aa1!';
		self::assertNotFalse($users->createUser($uid, $pass));
		self::assertNotFalse($users->createUser($uid . '-bim', $pass));

		self::assertSame($uid . '-bim-2', $this->svc()->provisionAlternative('test'));
		self::assertNotFalse($users->checkPassword($uid . '-bim', $pass), 'a alternativa ocupada também não é tocada');

		// já protegida: pedir outra alternativa é recusado (idempotência)
		try {
			$this->svc()->provisionAlternative('test');
			self::fail('a conta em uso já é a do app');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::INVALID, $e->getCode());
		}
	}

	public function testCreatorGroupsAreValidatedAndDeduplicated(): void {
		try {
			$this->svc()->setCreators(['admin', 'grupo-que-nao-existe'], 'test');
			self::fail('grupo inexistente');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::NOT_FOUND, $e->getCode());
		}
		self::assertSame(['admin'], $this->svc()->setCreators([' admin ', 'admin', ''], 'test'));
		self::assertSame([['id' => 'admin', 'name' => 'admin']], $this->svc()->status()['creators']['groups']);
		self::assertSame([], $this->svc()->setCreators([], 'test'));
		self::assertSame('info', $this->svc()->status()['creators']['state']);
	}

	public function testManagedGroupsAreRefusedAndADeletedGroupLeavesTheList(): void {
		foreach (['bimcde-12-gestao', ServiceAccountHardening::PROTECTED_GROUP] as $id) {
			try {
				$this->svc()->setCreators([$id], 'test');
				self::fail($id);
			} catch (ProjectException $e) {
				self::assertSame(ProjectException::INVALID, $e->getCode());
			}
		}
		try {
			$this->svc()->setCreators(array_map(static fn (int $i): string => 'g' . $i, range(1, AppSetup::MAX_CREATOR_GROUPS + 1)), 'test');
			self::fail('limite de grupos');
		} catch (ProjectException $e) {
			self::assertSame(ProjectException::INVALID, $e->getCode());
		}
		// grupo que foi excluído mas ainda consta na lista não trava o "Salvar"
		Server::get(IAppConfig::class)->setValueArray(Application::APP_ID, ProjectCreators::CONFIG_KEY, ['admin', 'grupo-ja-excluido']);
		self::assertSame(['admin'], $this->svc()->setCreators(['admin', 'grupo-ja-excluido'], 'test'));
	}

	public function testAnAccountTheAppCreatedAndNobodyUsedIsProtectedWithoutTheAdoptConfirmation(): void {
		$uid = $this->useAccount();
		$users = Server::get(IUserManager::class);
		self::assertNotFalse($users->createUser($uid, bin2hex(random_bytes(16)) . 'Aa1!'));
		// a proteção falhou no meio da criação: o app lembra que a conta é dele
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, AppSetup::KEY_PROVISIONED, $uid);
		$status = $this->svc()->status()['serviceAccount'];
		self::assertTrue($status['canCreate']);
		self::assertFalse($status['canAdopt']);
		self::assertSame('protected', $this->svc()->provisionAccount('test'));
		self::assertSame('ok', $this->svc()->status()['serviceAccount']['state']);
	}

	public function testUnsafeRetentionIsReplacedAndSafeRetentionIsLeftAlone(): void {
		$sys = Server::get(IConfig::class);
		$sys->setSystemValue('trashbin_retention_obligation', 'auto');
		$sys->setSystemValue('versions_retention_obligation', '7, 30');
		self::assertSame('todo', $this->svc()->status()['retention']['state']);

		self::assertSame(['trashbin_retention_obligation', 'versions_retention_obligation'], $this->svc()->applyRetention('test'));
		self::assertSame('90, 365', $sys->getSystemValueString('trashbin_retention_obligation'));
		self::assertSame('90, 365', $sys->getSystemValueString('versions_retention_obligation'));
		self::assertSame('ok', $this->svc()->status()['retention']['state']);

		$sys->setSystemValue('trashbin_retention_obligation', '60, 400');
		self::assertSame([], $this->svc()->applyRetention('test'), 'um valor seguro não é trocado');
		self::assertSame('60, 400', $sys->getSystemValueString('trashbin_retention_obligation'));
	}

	public function testOnlyNextcloudAdministratorsReachTheSetupApi(): void {
		foreach (['arq1', 'gestor1'] as $user) {
			self::assertSame(403, $this->setupCall($user, 'GET', '')->getStatusCode(), $user);
			self::assertSame(403, $this->setupCall($user, 'PUT', '/creators', ['groups' => ['admin']])->getStatusCode(), $user);
			self::assertSame(403, $this->setupCall($user, 'POST', '/retention')->getStatusCode(), $user);
			self::assertSame(403, $this->setupCall($user, 'POST', '/service-account', ['adopt' => true])->getStatusCode(), $user);
			self::assertSame(403, $this->setupCall($user, 'POST', '/service-account/alternative')->getStatusCode(), $user);
			self::assertSame(403, $this->setupCall($user, 'POST', '/service-account/existing')->getStatusCode(), $user);
			self::assertSame(403, $this->setupCall($user, 'GET', '/groups')->getStatusCode(), $user);
		}
		self::assertSame(401, $this->asUser(null)->get('index.php/apps/bimcde/api/v1/setup', ['http_errors' => false, 'headers' => ['Accept' => 'application/json']])->getStatusCode());

		$admin = $this->setupCall('admin', 'GET', '');
		self::assertSame(200, $admin->getStatusCode(), (string)$admin->getBody());
		$data = $this->json($admin);
		self::assertArrayHasKey('serviceAccount', $data);
		self::assertArrayHasKey('retention', $data);
		self::assertArrayHasKey('ready', $data);

		// corpo inválido: 400, não 404 com um grupo "Array"; sem o token CSRF: recusado
		self::assertSame(400, $this->setupCall('admin', 'PUT', '/creators', ['groups' => [['x']]])->getStatusCode());
		self::assertSame(400, $this->setupCall('admin', 'PUT', '/creators', ['groups' => ['bimcde-1-gestao']])->getStatusCode());
		[$client] = $this->session('admin');
		$noToken = $client->request('PUT', 'index.php/apps/bimcde/api/v1/setup/creators', ['json' => ['groups' => []], 'headers' => ['Accept' => 'application/json']]);
		self::assertSame(412, $noToken->getStatusCode());

		$groups = $this->json($this->setupCall('admin', 'GET', '/groups', ['search' => 'adm']));
		self::assertContains('admin', array_column($groups['groups'], 'id'));
	}

	/** @param array<string, mixed>|null $body */
	private function setupCall(string $user, string $method, string $path, ?array $body = null): \GuzzleHttp\Psr7\Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => ['requesttoken' => $token, 'Accept' => 'application/json']];
		if ($body !== null) {
			$options[$method === 'GET' ? 'query' : 'json'] = $body;
		}
		/** @var \GuzzleHttp\Psr7\Response */
		return $client->request($method, 'index.php/apps/bimcde/api/v1/setup' . $path, $options);
	}
}
