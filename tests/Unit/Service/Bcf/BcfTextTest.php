<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service\Bcf;

use OCA\BimCde\Service\Bcf\BcfText;
use PHPUnit\Framework\TestCase;

class BcfTextTest extends TestCase {
	public function testStripsControlCharactersAndTrims(): void {
		self::assertSame('ab', BcfText::clean("  a\x00b\x01 "));
		self::assertSame('', BcfText::clean("\x01\x02 \t\n"));
		self::assertSame("a\nb\tc", BcfText::clean("a\nb\tc"), 'quebra de linha e tabulação ficam');
		self::assertSame('ação – título', BcfText::clean(' ação – título '), 'UTF-8 intacto');
	}
}
