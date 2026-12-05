<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Storage;

use OCA\BimCde\Model\PathRule;
use OCA\BimCde\Model\Permission as P;
use OCA\BimCde\Service\PathRuleResolver;
use OCA\BimCde\Storage\MaskPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class MaskPolicyTest extends TestCase {
	private const WORK = P::READ | P::UPDATE | P::CREATE | P::DELETE;

	/** Obra legada típica: equipe 1 = ELE, equipe 2 = ARQ; pastas estruturais = raiz + ELE + ARQ. */
	private static function resolver(): PathRuleResolver {
		return new PathRuleResolver(
			[new PathRule('team:1', 'ELE', self::WORK), new PathRule('team:2', 'ARQ', self::WORK)],
			['ELE', 'ARQ'],
		);
	}

	/** @param list<string> $subjects */
	private static function policy(string $relation, string $offset, array $subjects): MaskPolicy {
		return new MaskPolicy(static fn (): array => [[
			'relation' => $relation, 'offset' => $offset, 'resolver' => self::resolver(), 'subjects' => $subjects,
		]]);
	}

	/** @return iterable<string, array{string, string, list<string>, string, int}> */
	public static function cases(): iterable {
		$in = MaskPolicy::RELATION_INSIDE;
		$has = MaskPolicy::RELATION_CONTAINS;
		// share = pasta da obra
		yield 'raiz da obra: estrutural, só leitura' => [$in, '', ['team:1'], '', P::READ];
		yield 'pasta da própria equipe: estrutural, cria mas não renomeia/apaga' => [$in, '', ['team:1'], 'ELE', P::READ | P::CREATE];
		yield 'dentro da própria equipe: trabalho, sem SHARE' => [$in, '', ['team:1'], 'ELE/x.pdf', self::WORK];
		yield 'equipe alheia: só leitura' => [$in, '', ['team:1'], 'ARQ/x.pdf', P::READ];
		yield 'sem participação: só leitura' => [$in, '', [], 'ELE/x.pdf', P::READ];
		yield 'dois papéis: soma' => [$in, '', ['team:1', 'team:2'], 'ARQ/x.pdf', self::WORK];
		yield 'prefixo parecido não casa' => [$in, '', ['team:1'], 'ELE2/x.pdf', P::READ];
		yield 'caminho com barras extras' => [$in, '', ['team:1'], '/ELE//a/', self::WORK];
		yield 'caminho inválido: só leitura' => [$in, '', ['team:1'], 'ELE/../ARQ/x', P::READ];
		// share = subpasta da obra (ex.: o dono compartilhou só ELE)
		yield 'share dentro da obra: raiz do share = ELE' => [$in, 'ELE', ['team:1'], '', P::READ | P::CREATE];
		yield 'share dentro da obra: arquivo' => [$in, 'ELE', ['team:1'], 'sub/x.pdf', self::WORK];
		yield 'share dentro da obra, outra equipe' => [$in, 'ELE', ['team:2'], 'sub/x.pdf', P::READ];
		// share = pasta acima da obra (ex.: "Obras", obra em "Obras/Obra A")
		yield 'acima: raiz do share é ancestral' => [$has, 'Obra A', ['team:1'], '', MaskPolicy::ANCESTOR_MASK];
		yield 'acima: pasta da obra = raiz da obra' => [$has, 'Obra A', ['team:1'], 'Obra A', P::READ];
		yield 'acima: dentro da obra' => [$has, 'Obra A', ['team:1'], 'Obra A/ELE/x', self::WORK];
		yield 'acima: outra obra/pasta irmã fica livre' => [$has, 'Obra A', ['team:1'], 'Obra B/x', P::ALL];
		yield 'acima: nome com prefixo igual não é a obra' => [$has, 'Obra A', ['team:1'], 'Obra AB/x', P::ALL];
		yield 'acima, mais fundo: ancestral intermediário' => [$has, '2024/Obra A', [], '2024', MaskPolicy::ANCESTOR_MASK];
		yield 'acima, mais fundo: irmão do ancestral' => [$has, '2024/Obra A', [], '2023/x', P::ALL];
	}

	/** @param list<string> $subjects */
	#[DataProvider('cases')]
	public function testMaskFor(string $relation, string $offset, array $subjects, string $path, int $expected): void {
		self::assertSame($expected, self::policy($relation, $offset, $subjects)->maskFor($path));
	}

	public function testNoBindingsMeansNoMask(): void {
		$p = new MaskPolicy(static fn (): array => []);
		self::assertFalse($p->isActive());
		self::assertSame(P::ALL, $p->maskFor('qualquer/coisa'));
	}

	public function testLoaderFailureIsFailClosedAndReported(): void {
		$errors = [];
		$calls = 0;
		$p = new MaskPolicy(
			static function () use (&$calls): array {
				$calls++;
				throw new RuntimeException('falhou');
			},
			static function (\Throwable $e) use (&$errors): void {
				$errors[] = $e->getMessage();
			},
		);
		self::assertSame(P::READ, $p->maskFor('ELE/x'));
		self::assertSame(P::READ, $p->maskFor(''));
		self::assertTrue($p->isActive());
		self::assertSame(['falhou'], $errors, 'erro registrado uma vez');
		self::assertSame(1, $calls, 'o carregamento não é repetido');
	}

	public function testLoaderIsLazyAndRunsOnce(): void {
		$calls = 0;
		$p = new MaskPolicy(static function () use (&$calls): array {
			$calls++;
			return [];
		});
		self::assertSame(0, $calls);
		$p->maskFor('a');
		$p->maskFor('b');
		$p->isActive();
		self::assertSame(1, $calls);
	}

	/** @return iterable<string, array{string, string, ?array{relation: string, offset: string}}> */
	public static function relations(): iterable {
		yield 'mesma pasta' => ['Obras/A', 'Obras/A', ['relation' => 'inside', 'offset' => '']];
		yield 'share dentro da obra' => ['Obras/A/ELE/x', 'Obras/A', ['relation' => 'inside', 'offset' => 'ELE/x']];
		yield 'obra dentro do share' => ['Obras', 'Obras/A', ['relation' => 'contains', 'offset' => 'A']];
		yield 'barras nas pontas' => ['/Obras/', '/Obras/A/', ['relation' => 'contains', 'offset' => 'A']];
		yield 'share = home inteira' => ['', 'Obras/A', ['relation' => 'contains', 'offset' => 'Obras/A']];
		yield 'sem relação' => ['Outras', 'Obras/A', null];
		yield 'prefixo parecido' => ['Obras/AB', 'Obras/A', null];
		yield 'irmão' => ['Obras/B', 'Obras/A', null];
	}

	/** @param ?array{relation: string, offset: string} $expected */
	#[DataProvider('relations')]
	public function testRelate(string $share, string $root, ?array $expected): void {
		self::assertSame($expected, MaskPolicy::relate($share, $root));
	}

	public function testProjectPathAndAncestor(): void {
		self::assertSame('ELE/x', MaskPolicy::projectPath('inside', '', 'ELE/x'));
		self::assertSame('ELE', MaskPolicy::projectPath('inside', 'ELE', ''));
		self::assertSame('', MaskPolicy::projectPath('contains', 'A', 'A'));
		self::assertNull(MaskPolicy::projectPath('contains', 'A', 'B'));
		self::assertTrue(MaskPolicy::isAncestor('', 'A'));
		self::assertTrue(MaskPolicy::isAncestor('x', 'x/A'));
		self::assertFalse(MaskPolicy::isAncestor('x/A', 'x/A'));
		self::assertFalse(MaskPolicy::isAncestor('x/B', 'x/A'));
		self::assertFalse(MaskPolicy::isAncestor('', ''));
	}
}
