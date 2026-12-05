<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use GuzzleHttp\Client;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ServiceAccountHardening;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.9: login bloqueado e proteção da conta de serviço. Tudo numa conta descartável
 * (`bimcdep…`); a conta `cde` real nunca é tocada nem desativada.
 */
class ProtectedAccountTest extends TestCase {
	private string $uid = '';
	private string $password = '';
	private ?IUser $user = null;

	protected function setUp(): void {
		$this->uid = 'bimcdep' . bin2hex(random_bytes(3));
		$this->password = bin2hex(random_bytes(12)) . 'Aa1!';
		$this->user = Server::get(IUserManager::class)->createUser($this->uid, $this->password) ?: null;
		self::assertNotNull($this->user);
	}

	protected function tearDown(): void {
		Server::get(ProtectedAccounts::class)->remove($this->uid);
		$this->user?->delete();
	}

	/** O Apache guarda a configuração do app em cache local por 3 s (AppConfig::LOCAL_CACHE_TTL). */
	private static function waitForConfigCache(): void {
		sleep(4);
	}

	private function dav(string $login, ?string $password = null): int {
		$client = new Client([
			'base_uri' => rtrim(getenv('NC_URL') ?: 'http://localhost:8080', '/') . '/',
			'http_errors' => false,
			'allow_redirects' => false,
			'timeout' => 60,
			'auth' => [$login, $password ?? $this->password],
		]);
		return $client->request('PROPFIND', 'remote.php/dav/files/' . rawurlencode($this->uid) . '/', ['headers' => ['Depth' => '0']])->getStatusCode();
	}

	/** @return list<string> ações da auditoria sobre uma conta (linhas sem obra) */
	private function actionsOn(string $uid): array {
		$qb = Server::get(IDBConnection::class)->getQueryBuilder();
		$qb->select('action')->from('bimcde_audit')
			->where($qb->expr()->eq('object_type', $qb->createNamedParameter('user')))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($uid)));
		return array_map('strval', $qb->executeQuery()->fetchFirstColumn());
	}

	public function testLoginIsRefusedOnlyForProtectedAccounts(): void {
		self::assertSame(207, $this->dav($this->uid), 'conta comum entra');

		Server::get(ProtectedAccounts::class)->add($this->uid);
		self::waitForConfigCache();
		self::assertSame(503, $this->dav($this->uid), 'senha certa, conta protegida');
		self::assertSame(503, $this->dav($this->uid, 'senha-errada'), 'a resposta não depende da senha');
		self::assertSame(503, $this->dav(strtoupper($this->uid)), 'maiúsculas levam à mesma conta');

		Server::get(ProtectedAccounts::class)->remove($this->uid);
		self::waitForConfigCache();
		self::assertSame(207, $this->dav($this->uid), 'desprotegida volta a entrar');
	}

	public function testHardeningDiscardsTheCredentialsAndKeepsTheAccountEnabled(): void {
		$hardening = Server::get(ServiceAccountHardening::class);
		$this->user->setSystemEMailAddress($this->uid . '@example.test');

		self::assertSame('not_protected', $hardening->status($this->user));
		$hardening->harden($this->uid, 'test');

		$user = Server::get(IUserManager::class)->get($this->uid);
		self::assertTrue($user->isEnabled(), 'a conta continua ativa');
		self::assertSame('', (string)$user->getSystemEMailAddress());
		self::assertTrue(Server::get(ProtectedAccounts::class)->isProtectedUid($this->uid));
		self::assertSame('ok', $hardening->status($user));
		self::assertTrue(Server::get(\OCP\IGroupManager::class)->isInGroup($this->uid, ServiceAccountHardening::PROTECTED_GROUP), 'no grupo que o admin exclui do User retention');
		self::waitForConfigCache();
		self::assertSame(503, $this->dav($this->uid), 'a senha antiga não vale mais e o login está bloqueado');
		self::assertSame(503, $this->dav($this->uid, 'qualquer'));

		self::assertContains('account.hardened', $this->actionsOn($this->uid));
		self::assertContains('account.login_blocked', $this->actionsOn(strtolower($this->uid)));

		// redefinir a senha (agora conhecida) é detectado
		$user->setPassword(bin2hex(random_bytes(12)) . 'Bb2!');
		self::assertSame('password_changed', $hardening->status($user));
	}
}
