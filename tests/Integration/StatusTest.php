<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Integration;

final class StatusTest extends IntegrationTestCase {
	public function testInstanceIsInstalledNextcloud35(): void {
		$res = $this->asUser(null)->get('status.php');
		$this->assertSame(200, $res->getStatusCode());
		$status = json_decode((string)$res->getBody(), true, flags: JSON_THROW_ON_ERROR);
		$this->assertTrue($status['installed']);
		$this->assertStringStartsWith('35.', $status['versionstring']);
	}

	public function testAppIsEnabledForLoggedInUser(): void {
		$res = $this->ocs('arq1', 'GET', 'cloud/capabilities');
		$this->assertSame(200, $res->getStatusCode());
		$page = $this->asUser('arq1')->get('index.php/apps/bimcde/');
		$this->assertSame(200, $page->getStatusCode(), 'página do app deve abrir para usuário logado');
	}

	public function testSeedLegacyShareIsVisibleToTeamMember(): void {
		$this->assertNotNull($this->propfindPermissions('ele1', 'Obra Legada/ARQ'), 'seed (dev/seed.sh) não aplicado?');
		$this->assertNull($this->propfindPermissions('leitor1', 'Obra Legada'));
	}
}
