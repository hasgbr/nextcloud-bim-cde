<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ServiceAccountHardening;
use OCA\BimCde\SetupCheck\ServiceAccountCheck;
use OCP\IAppConfig;
use OCP\IUserManager;
use OCP\Server;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.9: o setup check da conta de serviço. Usa uma conta temporária apontada em
 * `service_account` (a conta `cde` real nunca é alterada) e restaura a configuração depois.
 */
class ServiceAccountCheckTest extends TestCase {
	private ?string $tmp = null;
	private string $previous = 'cde';

	protected function setUp(): void {
		$this->previous = Server::get(IAppConfig::class)->getValueString(Application::APP_ID, 'service_account', 'cde');
	}

	protected function tearDown(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', $this->previous);
		if ($this->tmp !== null) {
			Server::get(IUserManager::class)->get($this->tmp)?->delete();
		}
	}

	public function testRealAccountHasNoError(): void {
		// a conta real do ambiente de dev pode ainda não ter sido protegida (aviso), mas nunca erro
		$r = Server::get(ServiceAccountCheck::class)->run();
		self::assertNotSame(SetupResult::ERROR, $r->getSeverity(), $r->getDescription() ?? '');
	}

	public function testHardenedAccountIsHealthyAndAPasswordResetIsAnError(): void {
		$this->tmp = 'bimcdec' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($this->tmp, bin2hex(random_bytes(16)) . 'Aa1!');
		self::assertNotFalse($user);
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', $this->tmp);
		$check = Server::get(ServiceAccountCheck::class);

		self::assertSame(SetupResult::WARNING, $check->run()->getSeverity(), 'ainda sem proteção');
		Server::get(ServiceAccountHardening::class)->harden($this->tmp, 'test');
		$r = $check->run();
		// pode restar o aviso do AppAPI (ambiente de dev), mas não o de login desbloqueado
		self::assertNotSame(SetupResult::ERROR, $r->getSeverity(), $r->getDescription() ?? '');
		self::assertStringNotContainsString('not blocked', (string)$r->getDescription());

		$user->setPassword(bin2hex(random_bytes(12)) . 'Bb2!');
		self::assertSame(SetupResult::ERROR, $check->run()->getSeverity());
		Server::get(ProtectedAccounts::class)->remove($this->tmp);
	}

	public function testLimitedQuotaIsAWarning(): void {
		$this->tmp = 'bimcdec' . bin2hex(random_bytes(3));
		$user = Server::get(IUserManager::class)->createUser($this->tmp, bin2hex(random_bytes(16)) . 'Aa1!');
		self::assertNotFalse($user);
		$user->setQuota('1 GB');
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', $this->tmp);

		$r = Server::get(ServiceAccountCheck::class)->run();
		self::assertSame(SetupResult::WARNING, $r->getSeverity());
		self::assertStringContainsString('quota', (string)$r->getDescription());
	}

	public function testMissingAccountIsAnError(): void {
		Server::get(IAppConfig::class)->setValueString(Application::APP_ID, 'service_account', 'bimcde-nao-existe');
		$r = Server::get(ServiceAccountCheck::class)->run();
		self::assertSame(SetupResult::ERROR, $r->getSeverity());
	}
}
