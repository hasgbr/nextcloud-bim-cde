<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Model;

use OCA\BimCde\Model\BcfDefaults;
use PHPUnit\Framework\TestCase;

class BcfDefaultsTest extends TestCase {
	public function testGuidIsAUniqueVersion4Uuid(): void {
		$seen = [];
		for ($i = 0; $i < 200; $i++) {
			$g = BcfDefaults::guid();
			self::assertTrue(BcfDefaults::isGuid($g), $g);
			self::assertSame('4', $g[14], 'versão 4');
			self::assertContains($g[19], ['8', '9', 'a', 'b'], 'variante RFC 4122');
			$seen[$g] = true;
		}
		self::assertCount(200, $seen);
	}

	public function testIsGuidRejectsMalformedValues(): void {
		foreach (['', 'abc', strtoupper(BcfDefaults::guid()), BcfDefaults::guid() . 'x', '../../etc/passwd', str_repeat('a', 36)] as $bad) {
			self::assertFalse(BcfDefaults::isGuid($bad), $bad);
		}
	}

	public function testDefaultListsAreNeutralCodes(): void {
		$e = BcfDefaults::extensions();
		self::assertSame(['open', 'in_progress', 'resolved', 'closed'], $e['topic_status']);
		foreach (['topic_type', 'topic_status', 'priority'] as $k) {
			foreach ($e[$k] as $code) {
				self::assertMatchesRegularExpression('/^[a-z_]+$/', $code, 'código sem rótulo nem idioma');
			}
		}
	}
}
