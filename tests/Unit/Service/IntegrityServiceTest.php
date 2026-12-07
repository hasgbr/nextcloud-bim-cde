<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Service\IntegrityService;
use PHPUnit\Framework\TestCase;

/** A amostra diária de verificação de integridade (etapa 5.11). */
class IntegrityServiceTest extends TestCase {
	private const DAY = 1798675200; // 2026-12-31 00:00 UTC

	public function testSamplingIsDeterministicPerFileAndDay(): void {
		for ($id = 1; $id <= 50; $id++) {
			self::assertSame(IntegrityService::sampled($id, self::DAY), IntegrityService::sampled($id, self::DAY + 3600), "arquivo $id: mesmo dia, mesmo resultado");
		}
	}

	public function testSamplingRoughlyMatchesThePercentage(): void {
		$n = 0;
		for ($id = 1; $id <= 5000; $id++) {
			$n += IntegrityService::sampled($id, self::DAY) ? 1 : 0;
		}
		self::assertGreaterThan(400, $n);
		self::assertLessThan(600, $n);
	}

	public function testSamplingRotatesAcrossDays(): void {
		$differs = 0;
		for ($id = 1; $id <= 200; $id++) {
			$differs += IntegrityService::sampled($id, self::DAY) !== IntegrityService::sampled($id, self::DAY + 86400) ? 1 : 0;
		}
		self::assertGreaterThan(0, $differs, 'amanhã a amostra é outra');
	}

	public function testPercentageBounds(): void {
		for ($id = 1; $id <= 100; $id++) {
			self::assertFalse(IntegrityService::sampled($id, self::DAY, 0));
			self::assertTrue(IntegrityService::sampled($id, self::DAY, 100));
		}
	}
}
