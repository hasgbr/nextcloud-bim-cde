<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Db\AclRule;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Exception\PathTraversalException;
use OCA\BimCde\Model\PathRule;
use OCA\BimCde\Model\Permission as P;
use OCA\BimCde\Service\PathRuleResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathRuleResolverTest extends TestCase {
	private const RW = P::READ | P::UPDATE | P::CREATE | P::DELETE;

	/**
	 * Regras de exemplo: obra legada em que cada disciplina edita só a sua pasta; o líder de ARQ
	 * também edita `ARQ/Ref`; a equipe 7 só cria em `HID/Entrada`; `EST/Lib` é só leitura para o
	 * team_member@team:3.
	 */
	private function resolver(): PathRuleResolver {
		return new PathRuleResolver([
			new PathRule('role:team_member', '', P::READ_ONLY),
			new PathRule('team:1', 'ELE', self::RW),
			new PathRule('team:2', 'ARQ', self::RW),
			new PathRule('team:3', 'EST', self::RW),
			new PathRule('role:team_member@team:3', 'EST/Lib', P::READ),
			new PathRule('role:team_lead', 'ARQ/Ref', self::RW),
			new PathRule('team:7', 'HID/Entrada', P::READ | P::CREATE),
			new PathRule('role:admin', '', P::ALL),
			new PathRule('team:9', 'Ação Elétrica/Ç', self::RW),
			// duas regras do mesmo sujeito no mesmo caminho somam bits
			new PathRule('team:8', 'GER', P::READ | P::UPDATE),
			new PathRule('team:8', 'GER/', P::CREATE),
		], ['ELE', 'ARQ', 'EST', 'HID', 'HID/Entrada', 'GER']);
	}

	/** @return array<string, array{string, list<string>, int}> */
	public static function cases(): array {
		$eleMember = ['role:team_member', 'team:1', 'role:team_member@team:1'];
		$arqMember = ['role:team_member', 'team:2', 'role:team_member@team:2'];
		$estMember = ['role:team_member', 'team:3', 'role:team_member@team:3'];
		$arqLead = ['role:team_lead', 'team:2', 'role:team_lead@team:2'];
		return [
			'raiz para membro: estrutural, só leitura' => ['', $eleMember, P::READ_ONLY],
			'raiz com barra' => ['/', $eleMember, P::READ_ONLY],
			'arquivo na raiz' => ['leia-me.txt', $eleMember, P::READ_ONLY],
			'pasta da própria equipe: estrutural perde UPDATE/DELETE' => ['ELE', $eleMember, P::READ | P::CREATE | P::SHARE],
			'arquivo na pasta da equipe' => ['ELE/planta.ifc', $eleMember, self::RW | P::SHARE],
			'aninhamento profundo' => ['ELE/a/b/c/d/e/f.pdf', $eleMember, self::RW | P::SHARE],
			'prefixo parecido ELE2 não casa ELE' => ['ELE2/x.pdf', $eleMember, P::READ_ONLY],
			'prefixo parecido ELEX/ não casa' => ['ELEX', $eleMember, P::READ_ONLY],
			'pasta de outra equipe' => ['ARQ/x.pdf', $eleMember, P::READ_ONLY],
			'mesma pasta para a equipe dona' => ['ARQ/x.pdf', $arqMember, self::RW | P::SHARE],
			'união de equipes (dois papéis)' => ['ARQ/x.pdf', array_merge($eleMember, $arqMember), self::RW | P::SHARE],
			'união: a outra pasta também' => ['ELE/x.pdf', array_merge($eleMember, $arqMember), self::RW | P::SHARE],
			'líder: regra mais específica do papel' => ['ARQ/Ref/a.pdf', $arqLead, self::RW],
			'líder sem regra de raiz: fora da equipe vale o padrão' => ['ELE/x.pdf', $arqLead, P::READ],
			'papel@equipe mais longo restringe dentro da equipe? não: OR com team:3' => ['EST/Lib/x.ifc', $estMember, self::RW | P::SHARE],
			'papel@equipe sozinho' => ['EST/Lib/x.ifc', ['role:team_member@team:3'], P::READ],
			'só CREATE (caixa de entrada)' => ['HID/Entrada/x.pdf', ['team:7'], P::READ | P::CREATE],
			'caixa de entrada estrutural' => ['HID/Entrada', ['team:7'], P::READ | P::CREATE],
			'sujeito sem regras: padrão READ' => ['ELE/x.pdf', ['role:reader'], P::READ],
			'sem sujeitos: padrão READ' => ['ELE/x.pdf', [], P::READ],
			'admin tudo, exceto em estrutural' => ['ELE/x.pdf', ['role:admin'], P::ALL],
			'admin na estrutural' => ['ELE', ['role:admin'], P::READ | P::CREATE | P::SHARE],
			'admin na raiz' => ['', ['role:admin'], P::READ | P::CREATE | P::SHARE],
			'acentos e espaços' => ['Ação Elétrica/Ç/memória de cálculo.pdf', ['team:9'], self::RW],
			'acentos decompostos (NFD) normalizam para NFC' => ["Ac\u{0327}a\u{0303}o Ele\u{0301}trica/C\u{0327}/x.pdf", ['team:9'], self::RW],
			'barras duplicadas e ponto' => ['ELE//./sub///x.pdf', $eleMember, self::RW | P::SHARE],
			'barra invertida' => ['ELE\\sub\\x.pdf', $eleMember, self::RW | P::SHARE],
			'barras nas pontas' => ['/ELE/x.pdf/', $eleMember, self::RW | P::SHARE],
			'mesmo sujeito e caminho somam bits (regra com barra final)' => ['GER/x', ['team:8'], P::READ | P::UPDATE | P::CREATE],
			'pasta estrutural com regra parcial' => ['GER', ['team:8'], P::READ | P::CREATE],
			'maiúsculas importam (ele ≠ ELE)' => ['ele/x.pdf', ['team:1'], P::READ],
		];
	}

	/** @param list<string> $subjects */
	#[DataProvider('cases')]
	public function testResolve(string $path, array $subjects, int $expected): void {
		$got = $this->resolver()->resolve($path, $subjects);
		$this->assertSame($expected, $got, sprintf('esperado %s, obtido %s', P::toDav($expected, true), P::toDav($got, true)));
	}

	/** @return array<string, array{string}> */
	public static function invalidPaths(): array {
		return [
			'pai' => ['..'],
			'pai no meio' => ['ELE/../ARQ'],
			'pai no fim' => ['ELE/..'],
			'pai com barra invertida' => ['ELE\\..\\ARQ'],
			'byte nulo' => ["ELE/x\0.pdf"],
		];
	}

	#[DataProvider('invalidPaths')]
	public function testRejectsTraversal(string $path): void {
		$this->expectException(PathTraversalException::class);
		$this->resolver()->resolve($path, ['team:1']);
	}

	public function testRejectsTraversalInRules(): void {
		$this->expectException(PathTraversalException::class);
		new PathRuleResolver([new PathRule('team:1', '../fora', P::ALL)]);
	}

	public function testRejectsTraversalInStructuralList(): void {
		$this->expectException(PathTraversalException::class);
		new PathRuleResolver([], ['ELE/../..']);
	}

	public function testTwoDotsInsideNameIsNotTraversal(): void {
		$this->assertSame('ELE/a..b/..c', PathRuleResolver::normalize('ELE/a..b/..c'));
	}

	public function testNoRulesAtAll(): void {
		$r = new PathRuleResolver([]);
		$this->assertSame(P::READ, $r->resolve('qualquer/coisa', ['team:1']));
		$this->assertSame(P::READ, $r->resolve('', ['team:1']));
	}

	public function testEmptyRuleGrantsNothingButRead(): void {
		$r = new PathRuleResolver([new PathRule('team:1', 'ELE', 0)]);
		// a regra casa (não cai no padrão) e não concede nada; READ é sempre mantido
		$this->assertSame(P::READ, $r->resolve('ELE/x', ['team:1']));
	}

	public function testCustomDefault(): void {
		$r = new PathRuleResolver([], [], P::READ_ONLY);
		$this->assertSame(P::READ_ONLY, $r->resolve('x', ['team:1']));
		// o padrão também respeita a raiz estrutural
		$r = new PathRuleResolver([], [], P::ALL);
		$this->assertSame(P::READ | P::CREATE | P::SHARE, $r->resolve('', []));
	}

	public function testIsStructural(): void {
		$r = $this->resolver();
		$this->assertTrue($r->isStructural(''));
		$this->assertTrue($r->isStructural('/ELE/'));
		$this->assertTrue($r->isStructural('HID/Entrada'));
		$this->assertFalse($r->isStructural('HID' . '/Outra'));
		$this->assertFalse($r->isStructural('ELE/sub'));
	}

	public function testNormalize(): void {
		$this->assertSame('', PathRuleResolver::normalize(''));
		$this->assertSame('', PathRuleResolver::normalize('/./'));
		$this->assertSame('a/b', PathRuleResolver::normalize('\\a\\\\b\\'));
		$this->assertSame("\u{00E7}", PathRuleResolver::normalize("c\u{0327}"));
	}

	public function testFromAclRules(): void {
		$mk = static function (?string $role, ?int $team, ?string $path, int $perms): AclRule {
			$r = new AclRule();
			$r->setRole($role);
			$r->setTeamId($team);
			$r->setPath($path);
			$r->setPermissions($perms);
			return $r;
		};
		$rules = PathRuleResolver::fromAclRules([
			$mk('team_member', null, null, P::READ),
			$mk(null, 4, 'ELE', self::RW),
			$mk('team_lead', 4, 'ELE/Ref', P::ALL),
			$mk(null, null, 'X', P::ALL), // sem sujeito: ignorada
		]);
		$this->assertCount(3, $rules);
		$this->assertEquals(new PathRule('role:team_member', '', P::READ), $rules[0]);
		$this->assertEquals(new PathRule('team:4', 'ELE', self::RW), $rules[1]);
		$this->assertEquals(new PathRule('role:team_lead@team:4', 'ELE/Ref', P::ALL), $rules[2]);
	}

	public function testSubjectsFor(): void {
		$mk = static function (string $role, ?int $team): Member {
			$m = new Member();
			$m->setRole($role);
			$m->setTeamId($team);
			return $m;
		};
		$subjects = PathRuleResolver::subjectsFor([
			$mk('team_member', 1),
			$mk('team_member', 1), // repetido (direto e por grupo)
			$mk('team_lead', 2),
			$mk('lead', null),
		]);
		$this->assertSame([
			'role:team_member', 'team:1', 'role:team_member@team:1',
			'role:team_lead', 'team:2', 'role:team_lead@team:2',
			'role:lead',
		], $subjects);
		$this->assertSame([], PathRuleResolver::subjectsFor([]));
	}

	public function testEndToEndWithEntities(): void {
		$rule = new AclRule();
		$rule->setTeamId(1);
		$rule->setPath('ELE');
		$rule->setPermissions(self::RW);
		$m = new Member();
		$m->setRole('team_member');
		$m->setTeamId(1);
		$r = new PathRuleResolver(PathRuleResolver::fromAclRules([$rule]), ['ELE']);
		$subjects = PathRuleResolver::subjectsFor([$m]);
		$this->assertSame(self::RW, $r->resolve('ELE/x.ifc', $subjects));
		$this->assertSame(P::READ | P::CREATE, $r->resolve('ELE', $subjects));
		$this->assertSame(P::READ, $r->resolve('ARQ/x.ifc', $subjects));
	}

	public function testFoldersAboveARestrictiveRuleAreStructural(): void {
		// `ELE/Projeto/Emitidos` é só leitura para a equipe; renomear `ELE/Projeto` escaparia da regra
		$r = new PathRuleResolver([
			new PathRule('team:1', 'ELE', self::RW),
			new PathRule('team:1', 'ELE/Projeto/Emitidos', P::READ),
		]);
		$member = ['team:1'];
		self::assertTrue($r->isStructural('ELE/Projeto'));
		self::assertTrue($r->isStructural('ELE'));
		self::assertFalse($r->isStructural('ELE/Projeto/Emitidos'));
		self::assertFalse($r->isStructural('ELE/Outra'));
		self::assertSame(P::READ | P::CREATE, $r->resolve('ELE/Projeto', $member));
		self::assertSame(self::RW, $r->resolve('ELE/Outra', $member));
		self::assertSame(P::READ, $r->resolve('ELE/Projeto/Emitidos', $member));
		// regras com todos os bits de escrita não travam as pastas acima
		$free = new PathRuleResolver([new PathRule('team:1', 'ELE/Projeto', self::RW)]);
		self::assertFalse($free->isStructural('ELE'));
	}
}
