<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Model;

use OCA\BimCde\Model\Role;
use PHPUnit\Framework\TestCase;

final class RoleTest extends TestCase {
	public function testCodesAreStable(): void {
		// gravados no banco: mudar quebra dados existentes
		$this->assertSame(
			['admin', 'appointing', 'lead', 'team_lead', 'team_member', 'reader'],
			array_map(static fn (Role $r) => $r->value, Role::cases()),
		);
	}

	public function testRequiresTeam(): void {
		$this->assertSame(
			[Role::TeamLead, Role::TeamMember],
			array_values(array_filter(Role::cases(), static fn (Role $r) => $r->requiresTeam())),
		);
	}

	public function testIsManagement(): void {
		$this->assertSame(
			[Role::Admin, Role::Lead],
			array_values(array_filter(Role::cases(), static fn (Role $r) => $r->isManagement())),
		);
	}
}
