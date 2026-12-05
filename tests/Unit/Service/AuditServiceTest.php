<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Service\AuditService;
use OCP\AppFramework\Utility\ITimeFactory;
use PHPUnit\Framework\TestCase;

final class AuditServiceTest extends TestCase {
	public function testLogInsertsEntry(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1_765_000_000);
		$mapper->expects($this->once())->method('insert')
			->with($this->callback(function (AuditEntry $e): bool {
				$this->assertSame(5, $e->getProjectId());
				$this->assertSame('gestor1', $e->getActorUid());
				$this->assertSame('member.added', $e->getAction());
				$this->assertSame('member', $e->getObjectType());
				$this->assertSame('12', $e->getObjectId());
				$this->assertSame(['role' => 'team_member'], $e->getData());
				$this->assertSame(1_765_000_000, $e->getCreatedAt());
				return true;
			}))
			->willReturnArgument(0);

		$e = (new AuditService($mapper, $time))->log(5, 'gestor1', 'member.added', 'member', '12', ['role' => 'team_member']);
		$this->assertSame('member.added', $e->getAction());
	}

	public function testSystemActionWithoutDataStoresNull(): void {
		$mapper = $this->createMock(AuditEntryMapper::class);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1);
		$mapper->expects($this->once())->method('insert')
			->with($this->callback(static fn (AuditEntry $e): bool => $e->getActorUid() === null
				&& $e->getProjectId() === null
				&& $e->getData() === null
				&& $e->getObjectType() === null))
			->willReturnArgument(0);

		(new AuditService($mapper, $time))->log(null, null, 'repair.run');
	}
}
