<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Service\ReconciliationService;
use PHPUnit\Framework\TestCase;

/** P.1: de onde vem a janela em que o app ficou fora. */
final class ReconciliationWindowTest extends TestCase {
	public function testTheDisableEventWins(): void {
		self::assertSame(['from' => 500, 'to' => 10000, 'source' => 'disabled_event'], ReconciliationService::window(10000, 500, 9990));
	}

	public function testAnOldHeartbeatMeansTheAppWasOff(): void {
		self::assertSame(['from' => 1000, 'to' => 10000, 'source' => 'heartbeat'], ReconciliationService::window(10000, 0, 1000));
	}

	public function testARecentHeartbeatIsAPlainUpdate(): void {
		self::assertNull(ReconciliationService::window(10000, 0, 10000 - ReconciliationService::GAP));
	}

	public function testNoSignalAtAll(): void {
		self::assertNull(ReconciliationService::window(10000, 0, 0));
	}

	public function testADisableTimeInTheFutureIsIgnored(): void {
		self::assertNull(ReconciliationService::window(10000, 20000, 9999));
	}
}
