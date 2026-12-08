<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Service\AppSetup;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class AppSetupTest extends TestCase {
	/** @return array<string, array{string, bool}> */
	public static function retention(): array {
		return [
			'padrão do Nextcloud' => ['auto', true],
			'automático nos dois' => ['auto, auto', true],
			'mínimo curto' => ['7, 365', true],
			'máximo automático' => ['90, auto', true],
			'máximo curto' => ['1, 7', true],
			'faixa recomendada' => [AppSetup::RECOMMENDED_RETENTION, false],
			'faixa longa' => ['60, 400', false],
			'expiração desligada' => ['disabled', false],
			'um número só, longo (o Nextcloud usa o mesmo como máximo)' => ['365', false],
			'um número só, curto' => ['7', true],
			'mínimo maior que o máximo (o Nextcloud iguala)' => ['400, 60', false],
			'texto inválido (lido como 0 dia)' => ['abc', true],
			'parte inválida' => ['90, xyz', true],
			'vazio' => ['', true],
			'três partes' => ['90, 365, 400', true],
			'número negativo' => ['-5, 365', true],
		];
	}

	#[DataProvider('retention')]
	public function testRetentionNeedsChange(string $value, bool $expected): void {
		self::assertSame($expected, AppSetup::retentionNeedsChange($value));
	}

	public function testTheRecommendedRetentionIsNeverChanged(): void {
		self::assertFalse(AppSetup::retentionNeedsChange(AppSetup::RECOMMENDED_RETENTION));
	}
}
