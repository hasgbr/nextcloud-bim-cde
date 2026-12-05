<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\AppInfo\Application;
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

	public function testRealAccountIsHealthy(): void {
		$r = Server::get(ServiceAccountCheck::class)->run();
		self::assertSame(SetupResult::SUCCESS, $r->getSeverity(), $r->getDescription() ?? '');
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
