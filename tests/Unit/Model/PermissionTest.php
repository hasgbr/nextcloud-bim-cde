<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Model;

use OCA\BimCde\Model\Permission as P;
use OCP\Constants;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PermissionTest extends TestCase {
	public function testMatchesOcpConstants(): void {
		$this->assertSame(1, P::READ);
		$this->assertSame(2, P::UPDATE);
		$this->assertSame(4, P::CREATE);
		$this->assertSame(8, P::DELETE);
		$this->assertSame(16, P::SHARE);
		$this->assertSame(Constants::PERMISSION_ALL, P::ALL);
		$this->assertSame(P::READ | P::SHARE, P::READ_ONLY);
	}

	public function testHas(): void {
		$this->assertTrue(P::has(P::ALL, P::READ | P::DELETE));
		$this->assertFalse(P::has(P::READ_ONLY, P::READ | P::UPDATE));
		$this->assertTrue(P::has(0, 0));
	}

	/** @return array<string, array{int, bool, string}> */
	public static function davCases(): array {
		return [
			'pasta, tudo' => [P::ALL, true, 'RGDNVCK'],
			'arquivo, tudo (CREATE não aparece)' => [P::ALL, false, 'RGDNVW'],
			'pasta, só leitura' => [P::READ_ONLY, true, 'RG'],
			'pasta estrutural' => [P::READ | P::SHARE | P::CREATE, true, 'RGCK'],
			'arquivo, leitura' => [P::READ, false, 'G'],
			'nada' => [0, true, ''],
		];
	}

	#[DataProvider('davCases')]
	public function testToDav(int $perms, bool $isDir, string $expected): void {
		$this->assertSame($expected, P::toDav($perms, $isDir));
	}
}
