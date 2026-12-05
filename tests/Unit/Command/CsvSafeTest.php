<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Command;

use OCA\BimCde\Command\ProjectMigrateLegacy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CsvSafeTest extends TestCase {
	/** @return array<string, array{string, string}> */
	public static function values(): array {
		return [
			'normal' => ['ARQ/modelo.ifc', 'ARQ/modelo.ifc'],
			'vazio' => ['', ''],
			'igual' => ['=HYPERLINK("x")', "'=HYPERLINK(\"x\")"],
			'mais' => ['+1', "'+1"],
			'menos' => ['-2', "'-2"],
			'arroba' => ['@SUM(A1)', "'@SUM(A1)"],
			'tab' => ["\tx", "'\tx"],
			'sinal no meio' => ['a=b', 'a=b'],
		];
	}

	#[DataProvider('values')]
	public function testCsvSafe(string $in, string $out): void {
		self::assertSame($out, ProjectMigrateLegacy::csvSafe($in));
	}
}
