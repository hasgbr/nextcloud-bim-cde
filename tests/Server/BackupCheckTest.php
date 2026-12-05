<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Command\BackupMarkVerified;
use OCA\BimCde\SetupCheck\BackupCheck;
use OCP\IAppConfig;
use OCP\Server;
use OCP\SetupCheck\SetupResult;
use PHPUnit\Framework\TestCase;

/**
 * Etapa 1.10: o setup check do teste de restauração do backup.
 */
class BackupCheckTest extends TestCase {
	private int $previous = 0;

	protected function setUp(): void {
		$this->previous = Server::get(IAppConfig::class)->getValueInt(Application::APP_ID, BackupMarkVerified::KEY, 0);
	}

	protected function tearDown(): void {
		Server::get(IAppConfig::class)->setValueInt(Application::APP_ID, BackupMarkVerified::KEY, $this->previous);
	}

	public function testNeverOldAndRecent(): void {
		$cfg = Server::get(IAppConfig::class);
		$check = Server::get(BackupCheck::class);

		$cfg->setValueInt(Application::APP_ID, BackupMarkVerified::KEY, 0);
		self::assertSame(SetupResult::WARNING, $check->run()->getSeverity());

		$cfg->setValueInt(Application::APP_ID, BackupMarkVerified::KEY, time() - 200 * 86400);
		self::assertSame(SetupResult::WARNING, $check->run()->getSeverity());

		$cfg->setValueInt(Application::APP_ID, BackupMarkVerified::KEY, time() - 5 * 86400);
		self::assertSame(SetupResult::SUCCESS, $check->run()->getSeverity());
	}
}
