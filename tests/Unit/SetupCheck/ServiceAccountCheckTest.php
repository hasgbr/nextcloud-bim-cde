<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\SetupCheck;

use OCA\BimCde\SetupCheck\ServiceAccountCheck;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ServiceAccountCheckTest extends TestCase {
	/** @return array<string, array{string, bool}> */
	public static function retention(): array {
		return [
			'auto' => ['auto', false],
			'disabled' => ['disabled', false],
			'mínimo e máximo longos' => ['30, 365', false],
			'mínimo curto, máximo auto' => ['7, auto', true],
			'mínimo curto, máximo longo' => ['7, 60', true],
			'tudo auto' => ['auto, auto', false],
			'máximo de 7 dias' => ['1, 7', true],
			'máximo de 29 dias' => ['auto, 29', true],
			'máximo de 30 dias' => ['auto, 30', false],
			'valor único curto' => ['7', true],
			'lixo' => ['abc', false],
		];
	}

	#[DataProvider('retention')]
	public function testRetentionTooShort(string $value, bool $expected): void {
		self::assertSame($expected, ServiceAccountCheck::retentionTooShort($value));
	}

	/** @return array<string, array{string, bool}> */
	public static function purge(): array {
		return [
			'padrão' => ['auto', true],
			'mínimo fixo, máximo auto' => ['90, auto', true],
			'mínimo auto, máximo fixo' => ['auto, 365', true],
			'faixa fixa' => ['90, 365', false],
			'desligado' => ['disabled', false],
			'valor único fixo' => ['90', false],
		];
	}

	#[DataProvider('purge')]
	public function testRetentionPurgesForSpace(string $value, bool $expected): void {
		self::assertSame($expected, ServiceAccountCheck::retentionPurgesForSpace($value));
	}
}
