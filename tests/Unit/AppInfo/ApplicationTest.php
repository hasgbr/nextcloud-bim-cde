<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\AppInfo;

use OCA\BimCde\AppInfo\Application;
use PHPUnit\Framework\TestCase;

final class ApplicationTest extends TestCase {
	public function testAppIdMatchesInfoXml(): void {
		$xml = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertNotFalse($xml);
		$this->assertSame((string)$xml->id, Application::APP_ID);
		$this->assertSame('BimCde', (string)$xml->namespace);
	}

	public function testDependsOnNextcloud35AndSupportedPhp(): void {
		$xml = simplexml_load_file(__DIR__ . '/../../../appinfo/info.xml');
		$this->assertNotFalse($xml);
		$nc = $xml->dependencies->nextcloud;
		$this->assertSame('35', (string)$nc['min-version']);
		$this->assertSame('35', (string)$nc['max-version']);
		$this->assertSame('8.3', (string)$xml->dependencies->php['min-version']);
	}
}
