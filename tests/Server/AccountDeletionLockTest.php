<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use GuzzleHttp\Client;
use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ProtectionUnlockService;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.10: trava contra a exclusão da conta dona. Tudo em contas descartáveis (`bimcdel…`);
 * a conta `cde` real nunca é excluída, desativada nem alterada. Os caminhos usam o mesmo código
 * da conta real: a conta de serviço configurada ou qualquer uid em `protected_accounts`.
 */
class AccountDeletionLockTest extends TestCase {
	/** @var list<string> */
	private array $tmp = [];
	private string $serviceAccount = 'cde';

	protected function setUp(): void {
		$this->serviceAccount = Server::get(IAppConfig::class)->getValueString(Application::APP_ID, 'service_account', 'cde');
	}

	protected function tearDown(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', $this->serviceAccount);
		$cfg = Server::get(IAppConfig::class);
		$cfg->deleteKey(Application::APP_ID, 'unlock_pending');
		$cfg->deleteKey(Application::APP_ID, 'unlock_grant');
		foreach ($this->tmp as $uid) {
			Server::get(ProtectedAccounts::class)->remove($uid);
			Server::get(IUserManager::class)->get($uid)?->delete();
		}
	}

	private function protectedUser(): IUser {
		$uid = 'bimcdel' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(12)) . 'Aa1!');
		self::assertNotFalse($user);
		$this->tmp[] = $uid;
		Server::get(ProtectedAccounts::class)->add($uid);
		$home = Server::get(IRootFolder::class)->getUserFolder($uid);
		$home->newFile('importante.txt', 'conteúdo que não pode sumir');
		return $user;
	}

	private function exists(string $uid): bool {
		return Server::get(IUserManager::class)->get($uid) !== null;
	}

	private function fileIntact(string $uid): bool {
		$home = Server::get(IRootFolder::class)->getUserFolder($uid);
		return $home->nodeExists('importante.txt') && $home->get('importante.txt')->getContent() === 'conteúdo que não pode sumir';
	}

	/** @return list<string> */
	private function actionsOn(string $uid): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('action')->from('bimcde_audit')
			->where($qb->expr()->eq('object_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($uid)));
		return array_map('strval', $qb->executeQuery()->fetchFirstColumn());
	}

	public function testDeletionIsAbortedBeforeAnyEffect(): void {
		$user = $this->protectedUser();
		$uid = $user->getUID();
		try {
			$user->delete();
			self::fail('a exclusão deveria ser bloqueada');
		} catch (OCSForbiddenException $e) {
			self::assertStringContainsString('protected against deletion', $e->getMessage());
		}
		self::assertTrue($this->exists($uid));
		self::assertTrue($user->isEnabled());
		self::assertTrue($this->fileIntact($uid), 'arquivos intactos');
		self::assertContains('account.deletion_blocked', $this->actionsOn($uid));
	}

	public function testOccAndOcsDeletionAreBlocked(): void {
		$user = $this->protectedUser();
		$uid = $user->getUID();

		exec('php ' . escapeshellarg('/var/www/nextcloud/occ') . ' user:delete ' . escapeshellarg($uid) . ' 2>&1', $out, $rc);
		self::assertNotSame(0, $rc, implode("\n", $out));
		// o Symfony quebra a mensagem em linhas
		self::assertStringContainsString('protectedagainstdeletion', (string)preg_replace('/\s+/', '', implode("\n", $out)));
		self::assertTrue($this->exists($uid), 'occ não excluiu');

		$adminUser = getenv('ADMIN_USER') ?: 'admin';
		$adminPass = getenv('ADMIN_PASS');
		if ($adminPass === false || $adminPass === '') {
			self::markTestIncomplete('ADMIN_PASS não definida: o caminho OCS não foi exercitado');
		}
		$res = (new Client(['base_uri' => rtrim(getenv('NC_URL') ?: 'http://localhost:8080', '/') . '/', 'http_errors' => false, 'auth' => [$adminUser, $adminPass]]))
			->request('DELETE', 'ocs/v2.php/cloud/users/' . rawurlencode($uid), ['headers' => ['OCS-APIRequest' => 'true', 'Accept' => 'application/json']]);
		self::assertSame(403, $res->getStatusCode(), (string)$res->getBody());
		self::assertStringContainsString('protected against deletion', (string)$res->getBody());
		self::assertTrue($this->exists($uid), 'OCS não excluiu');
		self::assertTrue($this->fileIntact($uid));
	}

	public function testTheServiceAccountIsAlwaysProtected(): void {
		$uid = 'bimcdel' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(12)) . 'Aa1!');
		self::assertNotFalse($user);
		$this->tmp[] = $uid;
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', $uid);
		self::assertFalse(in_array($uid, Server::get(ProtectedAccounts::class)->uids(), true), 'fora da lista: protegida só por ser a conta de serviço');
		$this->expectException(OCSForbiddenException::class);
		try {
			$user->delete();
		} finally {
			self::assertTrue($this->exists($uid));
		}
	}

	public function testTwoStepUnlockAllowsExactlyOneDeletion(): void {
		$a = $this->protectedUser();
		$b = $this->protectedUser();
		$unlock = Server::get(ProtectionUnlockService::class);

		// pedido inválido
		try {
			$unlock->request($a->getUID(), '  ', 'test');
			self::fail('motivo é obrigatório');
		} catch (ProjectException) {
		}
		try {
			$unlock->request('bimcde-nao-protegida', 'x', 'test');
			self::fail('só conta protegida');
		} catch (ProjectException) {
		}
		// código errado não libera
		$code = $unlock->request($a->getUID(), 'teste da trava', 'test');
		try {
			$unlock->confirm('ERRADO', 'test');
			self::fail('código errado');
		} catch (ProjectException) {
		}
		// sem confirmar, continua bloqueada
		try {
			$a->delete();
			self::fail('ainda bloqueada');
		} catch (OCSForbiddenException) {
		}
		$unlock->confirm($code, 'test');
		self::assertTrue($a->delete(), 'a exclusão liberada passa uma vez');
		self::assertFalse($this->exists($a->getUID()));
		self::assertContains('account.deletion_allowed', $this->actionsOn($a->getUID()));

		// a liberação foi gasta: a outra conta continua protegida
		try {
			$b->delete();
			self::fail('a liberação vale para uma exclusão só');
		} catch (OCSForbiddenException) {
		}
		self::assertTrue($this->exists($b->getUID()));
		self::assertTrue($this->fileIntact($b->getUID()));
	}

	public function testOwnerOfAProjectIsProtectedFromDeletion(): void {
		$uid = 'bimcdel' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($uid, bin2hex(random_bytes(12)) . 'Aa1!');
		self::assertNotFalse($user);
		$this->tmp[] = $uid;
		$mapper = Server::get(ProjectMapper::class);
		$p = new Project();
		$p->setCode('D' . strtoupper(bin2hex(random_bytes(3))));
		$p->setName('Obra do dono descartável');
		$p->setStatus('active');
		$p->setMode('legacy');
		$p->setOwnerUid($uid);
		$p->setCreatedAt(time());
		$p->setCreatedBy('test');
		$p = $mapper->insert($p);
		try {
			self::assertTrue(Server::get(ProtectedAccounts::class)->isDeletionProtected($uid));
			self::assertTrue(Server::get(ProtectedAccounts::class)->isDeletionProtected(strtoupper($uid)));
			try {
				$user->delete();
				self::fail('o dono de uma obra não pode ser excluído');
			} catch (OCSForbiddenException) {
			}
			self::assertTrue($this->exists($uid));
		} finally {
			$mapper->delete($p);
		}
		// sem a obra, a conta volta a ser comum
		self::assertFalse(Server::get(ProtectedAccounts::class)->isDeletionProtected($uid));
	}

	public function testGrantForAnotherAccountOrExpiredDoesNotWork(): void {
		$a = $this->protectedUser();
		$b = $this->protectedUser();
		$cfg = Server::get(IAppConfig::class);

		// liberação de outra conta
		$cfg->setValueString(Application::APP_ID, 'unlock_grant', Server::get(ProtectionUnlockService::class)->grantPayload(strtolower($b->getUID()), time() + 600), lazy: true);
		try {
			$a->delete();
			self::fail('liberação de outra conta');
		} catch (OCSForbiddenException) {
		}
		// liberação sem assinatura (gravada pela API de configuração por um admin web)
		$cfg->setValueString(Application::APP_ID, 'unlock_grant', json_encode(['uid' => strtolower($a->getUID()), 'until' => time() + 600]), lazy: true);
		try {
			$a->delete();
			self::fail('liberação sem assinatura');
		} catch (OCSForbiddenException) {
		}
		// liberação com assinatura inválida
		$cfg->setValueString(Application::APP_ID, 'unlock_grant', json_encode(['uid' => strtolower($a->getUID()), 'until' => time() + 600, 'sig' => str_repeat('0', 64)]), lazy: true);
		try {
			$a->delete();
			self::fail('liberação com assinatura inválida');
		} catch (OCSForbiddenException) {
		}
		// liberação expirada
		$cfg->setValueString(Application::APP_ID, 'unlock_grant', Server::get(ProtectionUnlockService::class)->grantPayload(strtolower($a->getUID()), time() - 1), lazy: true);
		try {
			$a->delete();
			self::fail('liberação expirada');
		} catch (OCSForbiddenException) {
		}
		self::assertTrue($this->exists($a->getUID()));
		self::assertTrue($this->exists($b->getUID()));
	}
}
