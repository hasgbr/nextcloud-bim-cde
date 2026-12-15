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

	/** @return array<string, array{bool, bool, ?string, bool, bool, string}> */
	public static function install(): array {
		return [
			'criação automática desligada' => [false, false, null, false, false, 'skip'],
			'conta não existe' => [true, false, null, false, false, 'create'],
			'conta não existe, uid escolhido pelo admin' => [true, true, null, false, false, 'create'],
			'criada pelo app, proteção falhou' => [true, false, 'not_protected', true, false, 'resume'],
			'criada pelo app e protegida (reinstalação)' => [true, false, 'ok', true, false, 'skip'],
			'de uma pessoa, uid padrão, sem obras' => [true, false, 'not_protected', false, false, 'fallback'],
			'de uma pessoa, mas o admin escolheu o uid' => [true, true, 'not_protected', false, false, 'skip'],
			'de uma pessoa, mas já há obras nela' => [true, false, 'not_protected', false, true, 'skip'],
			'já adotada e protegida' => [true, false, 'ok', false, false, 'skip'],
		];
	}

	#[DataProvider('install')]
	public function testInstallDecision(bool $auto, bool $configured, ?string $state, bool $createdByApp, bool $hasProjects, string $expected): void {
		self::assertSame($expected, AppSetup::installDecision($auto, $configured, $state, $createdByApp, $hasProjects));
	}

	public function testAlternativeUids(): void {
		$list = AppSetup::alternativeUids('cde');
		self::assertSame(['cde-bim', 'cde-bim-2', 'cde-bim-3'], array_slice($list, 0, 3));
		self::assertCount(AppSetup::MAX_ALTERNATIVES, $list);
		self::assertSame(count($list), count(array_unique($list)));
	}

	public function testTheRecommendedRetentionIsNeverChanged(): void {
		self::assertFalse(AppSetup::retentionNeedsChange(AppSetup::RECOMMENDED_RETENTION));
	}
}
