<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Model;

use OCA\BimCde\Model\AreaPermissions;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Model\Role;
use PHPUnit\Framework\TestCase;

/** ADR-011: permissões por papel e área editáveis pelo administrador da obra. */
final class AreaPermissionsTest extends TestCase {
	public function testDefaultIsThePlanModel(): void {
		$all = AreaPermissions::all(null);
		self::assertSame('write', $all['admin']['mgmt']);
		self::assertSame('write', $all['lead']['reference']);
		self::assertSame('read', $all['team_member']['mgmt']);
		self::assertSame('read', $all['appointing']['published']);
		self::assertSame('none', $all['team_member']['wip_other']);
		self::assertSame('read', $all['reader']['published']);
		self::assertSame('none', $all['reader']['shared']);
	}

	public function testDefaultGrantsReplaceTheOldManagementGroup(): void {
		$grants = array_map(static fn (array $g) => $g['role']->value . ':' . $g['area'] . ':' . $g['bits'], AreaPermissions::grants([]));
		$w = (string)AreaPermissions::bits('write');
		self::assertSame(["admin:mgmt:$w", "admin:reference:$w", "lead:mgmt:$w", "lead:reference:$w"], $grants);
		self::assertSame([Role::Admin, Role::Lead], AreaPermissions::rolesWithGrants(null));
	}

	public function testFloorsAndLocks(): void {
		self::assertSame(['write'], AreaPermissions::options(Role::Admin, 'mgmt'), 'admin não se tranca fora');
		self::assertSame(['read', 'write'], AreaPermissions::options(Role::Admin, 'shared'));
		self::assertSame(['read', 'write'], AreaPermissions::options(Role::TeamMember, 'published'), 'leitura vem do share de Obra/');
		self::assertSame(['none', 'read', 'write'], AreaPermissions::options(Role::Reader, 'archived'));
		self::assertSame(['read', 'write'], AreaPermissions::options(Role::Reader, 'published'));
		self::assertSame(['none', 'read', 'write'], AreaPermissions::options(Role::Lead, 'wip_other'));
		self::assertSame([], AreaPermissions::options(Role::TeamMember, 'wip_own'), 'WIP da própria equipe não é editável');
	}

	public function testWithStoresOnlyTheDifferenceAndValidates(): void {
		$s = AreaPermissions::with(['allow_reshare' => true], Role::TeamMember, 'reference', 'write');
		self::assertTrue($s['allow_reshare']);
		self::assertSame(['team_member' => ['reference' => 'write']], $s[AreaPermissions::SETTINGS_KEY]);
		self::assertSame('write', AreaPermissions::level($s, Role::TeamMember, 'reference'));

		$s = AreaPermissions::with($s, Role::Lead, 'mgmt', 'read');
		self::assertSame('read', AreaPermissions::level($s, Role::Lead, 'mgmt'));
		self::assertNotContains(Role::Lead, array_map(static fn (array $g) => $g['role'], array_filter(AreaPermissions::grants($s), static fn (array $g) => $g['area'] === 'mgmt')));

		// voltar ao padrão apaga a entrada
		$s = AreaPermissions::with($s, Role::TeamMember, 'reference', 'read');
		$s = AreaPermissions::with($s, Role::Lead, 'mgmt', 'write');
		self::assertArrayNotHasKey(AreaPermissions::SETTINGS_KEY, $s);

		$this->expectException(\InvalidArgumentException::class);
		AreaPermissions::with(null, Role::Admin, 'mgmt', 'read');
	}

	public function testInvalidStoredValuesFallBackToDefault(): void {
		$s = [AreaPermissions::SETTINGS_KEY => ['admin' => ['mgmt' => 'none'], 'team_member' => ['shared' => 'bogus', 'wip_own' => 'write']]];
		self::assertSame('write', AreaPermissions::level($s, Role::Admin, 'mgmt'));
		self::assertSame('read', AreaPermissions::level($s, Role::TeamMember, 'shared'));
	}

	public function testSensitiveAreasAndBits(): void {
		foreach (['shared', 'published', 'archived', 'wip_other'] as $a) {
			self::assertTrue(AreaPermissions::isSensitive($a), $a);
		}
		self::assertFalse(AreaPermissions::isSensitive('mgmt'));
		self::assertFalse(AreaPermissions::isSensitive('reference'));
		self::assertSame(Permission::READ, AreaPermissions::bits('read'));
		self::assertSame(0, AreaPermissions::bits('none'));
		self::assertSame(Permission::READ | Permission::UPDATE | Permission::CREATE | Permission::DELETE, AreaPermissions::bits('write'));
	}

	public function testReaderGrantsForPublishedWriteAndArchivedRead(): void {
		$s = AreaPermissions::with(null, Role::Reader, 'published', 'write');
		$s = AreaPermissions::with($s, Role::Reader, 'archived', 'read');
		$reader = array_values(array_filter(AreaPermissions::grants($s), static fn (array $g) => $g['role'] === Role::Reader));
		self::assertSame(['published', 'archived'], array_column($reader, 'area'));
	}
}
