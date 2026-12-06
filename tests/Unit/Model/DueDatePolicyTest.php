<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Model;

use OCA\BimCde\Model\DueDatePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DueDatePolicyTest extends TestCase {
	private const NOW = 1796558400; // 2026-12-06 12:00:00 UTC

	/** @return iterable<string, array{string, ?string, int}> prazo (dia UTC), aviso esperado e dias */
	public static function cases(): iterable {
		yield 'longe: sem aviso' => ['2026-12-11', null, 0];
		yield 'em 4 dias: sem aviso' => ['2026-12-10', null, 0];
		yield 'em 3 dias: D-3' => ['2026-12-09', DueDatePolicy::SOON, 3];
		yield 'em 2 dias' => ['2026-12-08', DueDatePolicy::SOON, 2];
		yield 'amanhã' => ['2026-12-07', DueDatePolicy::SOON, 1];
		yield 'hoje: D-0' => ['2026-12-06', DueDatePolicy::TODAY, 0];
		yield 'ontem: vencido' => ['2026-12-05', DueDatePolicy::LATE, -1];
		yield 'há 7 dias: ainda é aviso' => ['2026-11-29', DueDatePolicy::LATE, -7];
		yield 'há 8 dias: atraso antigo, sem aviso' => ['2026-11-28', null, 0];
		yield 'há um mês: atraso antigo, sem aviso' => ['2026-11-06', null, 0];
	}

	#[DataProvider('cases')]
	public function testClassify(string $day, ?string $kind, int $days): void {
		$due = (int)strtotime($day . ' 00:00:00 UTC');
		$r = DueDatePolicy::classify($due, self::NOW);
		if ($kind === null) {
			$this->assertNull($r);
			return;
		}
		$this->assertSame(['kind' => $kind, 'days' => $days], $r);
	}

	public function testTheHourOfTheDayDoesNotMatter(): void {
		$due = (int)strtotime('2026-12-06 23:59:59 UTC');
		$this->assertSame(0, DueDatePolicy::daysLeft($due, (int)strtotime('2026-12-06 00:00:00 UTC')));
		$this->assertSame(-1, DueDatePolicy::daysLeft($due, (int)strtotime('2026-12-07 00:00:00 UTC')));
	}

	public function testHorizonCoversExactlyTheWindow(): void {
		$h = DueDatePolicy::horizon(self::NOW);
		$this->assertSame((int)strtotime('2026-12-10 00:00:00 UTC'), $h);
		$this->assertNotNull(DueDatePolicy::classify($h - 1, self::NOW));
		$this->assertNull(DueDatePolicy::classify($h, self::NOW));
	}

	public function testEarliestIsTheStartOfTheLateWindow(): void {
		$e = DueDatePolicy::earliest(self::NOW);
		$this->assertSame((int)strtotime('2026-11-29 00:00:00 UTC'), $e);
		$this->assertNotNull(DueDatePolicy::classify($e, self::NOW));
		$this->assertNull(DueDatePolicy::classify($e - 1, self::NOW));
	}

	public function testOnlyResolvedAndClosedAreFinished(): void {
		$this->assertTrue(DueDatePolicy::isOpen('open'));
		$this->assertTrue(DueDatePolicy::isOpen('in_progress'));
		$this->assertTrue(DueDatePolicy::isOpen('a-custom-status'));
		$this->assertFalse(DueDatePolicy::isOpen('resolved'));
		$this->assertFalse(DueDatePolicy::isOpen('closed'));
	}
}
