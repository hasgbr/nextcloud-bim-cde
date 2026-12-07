<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Audit;

use OCA\BimCde\Audit\AuditHasher;
use OCP\IConfig;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class AuditHasherTest extends TestCase {
	private function hasher(string $secret = 'segredo-de-teste'): AuditHasher {
		$config = $this->createMock(IConfig::class);
		$config->method('getSystemValueString')->willReturn($secret);
		return new AuditHasher($config);
	}

	/** @return list<mixed> argumentos de seal() */
	private function base(): array {
		return [null, 7, 1, 7, 'gestor1', 'project.created', 'project', '7', ['a' => 1, 'b' => ['x' => 'y']], 1_765_000_000];
	}

	public function testTheSealIsAHexHmacAndDeterministic(): void {
		$a = $this->hasher()->seal(...$this->base());
		self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
		self::assertSame($a, $this->hasher()->seal(...$this->base()));
	}

	public function testEveryFieldChangesTheSeal(): void {
		$h = $this->hasher();
		$orig = $h->seal(...$this->base());
		$mutations = [
			0 => str_repeat('b', 64), 1 => 8, 2 => 2, 3 => 8, 4 => 'outro', 5 => 'project.updated', 6 => 'member', 7 => '8',
			8 => ['a' => 1, 'b' => ['x' => 'z']], 9 => 1_765_000_001,
		];
		foreach ($mutations as $i => $value) {
			$args = $this->base();
			$args[$i] = $value;
			self::assertNotSame($orig, $h->seal(...$args), "o campo #$i precisa entrar no selo");
		}
		$args = $this->base();
		$args[8] = null;
		self::assertNotSame($orig, $h->seal(...$args), 'sem dados é diferente de com dados');
	}

	public function testTheKeyOrderOfTheDataDoesNotMatter(): void {
		$h = $this->hasher();
		$a = $this->base();
		$b = $this->base();
		$b[8] = ['b' => ['x' => 'y'], 'a' => 1];
		self::assertSame($h->seal(...$a), $h->seal(...$b), 'o MySQL reordena as chaves do JSON; o selo não pode depender disso');
		// listas continuam ordenadas
		$a[8] = ['ids' => [1, 2, 3]];
		$b[8] = ['ids' => [3, 2, 1]];
		self::assertNotSame($h->seal(...$a), $h->seal(...$b));
	}

	public function testUnicodeAndSlashesAreCanonical(): void {
		self::assertSame('{"a":"ção/ü","b":[1,2]}', AuditHasher::canonical(['b' => [1, 2], 'a' => 'ção/ü']));
		self::assertSame('{"x":1.0}', AuditHasher::canonical(['x' => 1.0]));
	}

	public function testADifferentInstanceSecretGivesADifferentSeal(): void {
		self::assertNotSame($this->hasher('um')->seal(...$this->base()), $this->hasher('dois')->seal(...$this->base()));
	}

	public function testAnEmptySecretRefusesToSeal(): void {
		$this->expectException(RuntimeException::class);
		$this->hasher('')->seal(...$this->base());
	}

	public function testExportSealsDoNotCollideWithEntrySeals(): void {
		$h = $this->hasher();
		$context = ['format' => 'x', 'count' => 1];
		self::assertNotSame($h->sealExport($context), $h->seal(null, 0, 0, null, null, '', null, null, $context, 0));
		self::assertSame($h->sealExport(['count' => 1, 'format' => 'x']), $h->sealExport($context));
		self::assertTrue($h->equals($h->sealExport($context), $h->sealExport($context)));
		self::assertFalse($h->equals('abc', null));
	}
}
