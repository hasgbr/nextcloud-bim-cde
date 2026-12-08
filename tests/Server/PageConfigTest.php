<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OC\InitialStateService;
use OCA\BimCde\Controller\PageController;
use OCA\BimCde\Service\AppSetup;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Server;
use PHPUnit\Framework\TestCase;

/**
 * Aviso de configuração inicial na página principal: só administradores do Nextcloud o recebem, e só
 * enquanto a configuração está incompleta.
 */
class PageConfigTest extends TestCase {
	protected function tearDown(): void {
		Server::get(IUserSession::class)->setUser(null);
	}

	/** @return array<string, mixed> */
	private function configFor(string $uid): array {
		Server::get(IUserSession::class)->setUser(Server::get(IUserManager::class)->get($uid));
		Server::get(PageController::class)->index();
		$raw = Server::get(InitialStateService::class)->getInitialStates()['bimcde-config'] ?? null;
		self::assertNotNull($raw);
		$data = json_decode(is_string($raw) ? $raw : (string)json_encode($raw), true);
		self::assertIsArray($data);
		return $data;
	}

	public function testOnlyAdministratorsGetTheSetupNotice(): void {
		$admin = $this->configFor('admin');
		self::assertSame(!Server::get(AppSetup::class)->status()['ready'], $admin['setupPending']);
		self::assertStringContainsString('/settings/admin/bimcde', (string)$admin['setupUrl']);

		$user = $this->configFor('arq1');
		self::assertFalse($user['setupPending']);
		self::assertSame('', $user['setupUrl']);
	}
}
