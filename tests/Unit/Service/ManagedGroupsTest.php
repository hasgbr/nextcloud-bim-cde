<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\Compensation;
use OCA\BimCde\Service\ManagedGroups;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ManagedGroupsTest extends TestCase {
	public function testNames(): void {
		self::assertSame('bimcde-12-membros', ManagedGroups::members(12));
		self::assertSame('bimcde-12-leitores', ManagedGroups::readers(12));
		self::assertSame('bimcde-12-gestao', ManagedGroups::management(12));
		self::assertSame('bimcde-12-eq-ELE', ManagedGroups::team(12, 'ELE'));
		self::assertSame(12, ManagedGroups::projectIdOf('bimcde-12-eq-ELE'));
		self::assertNull(ManagedGroups::projectIdOf('bimcde-test-abc'));
		self::assertNull(ManagedGroups::projectIdOf('admin'));
		self::assertNull(ManagedGroups::projectIdOf('xbimcde-12-membros'));
	}

	public function testGroupsPerRole(): void {
		self::assertSame(['bimcde-1-leitores', 'bimcde-1-papel-reader'], ManagedGroups::forRole(1, Role::Reader));
		self::assertSame(['bimcde-1-membros', 'bimcde-1-papel-admin'], ManagedGroups::forRole(1, Role::Admin));
		foreach ([Role::Appointing, Role::Lead, Role::TeamLead, Role::TeamMember] as $r) {
			self::assertSame(['bimcde-1-membros', 'bimcde-1-papel-' . $r->value], ManagedGroups::forRole(1, $r), $r->value);
		}
		self::assertSame(1, ManagedGroups::projectIdOf(ManagedGroups::role(1, Role::TeamLead)));
	}

	public function testCompensationRunsInReverseAndContinuesOnError(): void {
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');
		$c = new Compensation($logger);
		$order = [];
		$c->add('a', function () use (&$order) {
			$order[] = 'a';
		});
		$c->add('b', static function () {
			throw new \RuntimeException('x');
		});
		$c->add('c', function () use (&$order) {
			$order[] = 'c';
		});
		self::assertSame(['b'], $c->rollback());
		self::assertSame(['c', 'a'], $order);
		self::assertSame([], $c->rollback(), 'o diário é esvaziado');
	}

	public function testCommitForgetsSteps(): void {
		$c = new Compensation($this->createMock(LoggerInterface::class));
		$c->add('a', static function () {
			throw new \RuntimeException('não deveria rodar');
		});
		$c->commit();
		self::assertSame([], $c->rollback());
	}
}
