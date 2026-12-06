<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Naming;

use InvalidArgumentException;
use OCA\BimCde\Naming\NamingConvention;
use OCA\BimCde\Naming\NamingError;
use OCA\BimCde\Naming\NamingField;
use OCA\BimCde\Naming\NamingMessages;
use OCA\BimCde\Naming\NamingValidator;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class NamingValidatorTest extends TestCase {
	private NamingValidator $validator;

	protected function setUp(): void {
		$this->validator = new NamingValidator();
	}

	/** @param list<NamingError> $errors @return list<string> */
	private static function summary(array $errors): array {
		return array_map(static fn (NamingError $e) => $e->kind . ':' . ($e->field ?? '-') . ':' . ($e->value ?? ''), $errors);
	}

	/** @return iterable<string, array{string, list<string>}> */
	public static function names(): iterable {
		// válidos (a convenção padrão da obra OBR1)
		yield 'válido ifc' => ['OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc', []];
		yield 'válido pdf' => ['OBR1-EST-01-P02-DR-S-0123.pdf', []];
		yield 'válido sem extensão' => ['OBR1-ELE-ZZ-ZZ-M3-E-0001', []];
		yield 'válido com nível de 3 caracteres' => ['OBR1-HID-B1-B01-SP-H-9999.docx', []];
		yield 'válido com caminho' => ['pasta/sub/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc', []];
		yield 'válido com caminho do Windows' => ['C:\\x\\OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc', []];
		yield 'extensão em maiúsculas' => ['OBR1-ARQ-ZZ-ZZ-M3-A-0001.IFC', []];
		// vazios
		yield 'vazio' => ['', ['empty_name:-:']];
		yield 'só a extensão' => ['.ifc', ['empty_name:-:']];
		yield 'só espaços' => ['   ', ['empty_name:-:']];
		// campos faltando
		yield 'sem número' => ['OBR1-ARQ-ZZ-ZZ-M3-A.ifc', ['missing:number:']];
		yield 'só a obra' => ['OBR1.ifc', ['missing:originator:', 'missing:volume:', 'missing:level:', 'missing:type:', 'missing:discipline:', 'missing:number:']];
		yield 'campo vazio no meio' => ['OBR1--ZZ-ZZ-M3-A-0001.ifc', ['missing:originator:']];
		// códigos errados
		yield 'obra errada' => ['XXXX-ARQ-ZZ-ZZ-M3-A-0001.ifc', ['invalid:project:XXXX']];
		yield 'tipo fora da lista' => ['OBR1-ARQ-ZZ-ZZ-ZZ-A-0001.ifc', ['invalid:type:ZZ']];
		yield 'disciplina em minúscula' => ['OBR1-ARQ-ZZ-ZZ-M3-a-0001.ifc', ['invalid:discipline:a']];
		yield 'número com letra' => ['OBR1-ARQ-ZZ-ZZ-M3-A-00A1.ifc', ['invalid:number:00A1']];
		yield 'número curto' => ['OBR1-ARQ-ZZ-ZZ-M3-A-001.ifc', ['invalid:number:001']];
		yield 'originador em minúscula' => ['OBR1-arq-ZZ-ZZ-M3-A-0001.ifc', ['invalid:originator:arq']];
		yield 'originador longo' => ['OBR1-ARQUITETO-ZZ-ZZ-M3-A-0001.ifc', ['invalid:originator:ARQUITETO']];
		yield 'volume de um caractere' => ['OBR1-ARQ-Z-ZZ-M3-A-0001.ifc', ['invalid:volume:Z']];
		yield 'acento no código' => ['OBR1-ARQ-ZZ-ZÁ-M3-A-0001.ifc', ['invalid:level:ZÁ']];
		yield 'espaço no código' => ['OBR1-ARQ-ZZ-Z Z-M3-A-0001.ifc', ['invalid:level:Z Z']];
		// partes a mais e vários erros
		yield 'parte extra' => ['OBR1-ARQ-ZZ-ZZ-M3-A-0001-REV2.ifc', ['extra:-:REV2']];
		yield 'duas partes extras' => ['OBR1-ARQ-ZZ-ZZ-M3-A-0001-A-B.ifc', ['extra:-:A-B']];
		yield 'nome livre' => ['planta final.pdf', ['invalid:project:planta final', 'missing:originator:', 'missing:volume:', 'missing:level:', 'missing:type:', 'missing:discipline:', 'missing:number:']];
		yield 'vários erros' => ['XXXX-A-ZZ-ZZ-ZZ-a-1.ifc', ['invalid:project:XXXX', 'invalid:originator:A', 'invalid:type:ZZ', 'invalid:discipline:a', 'invalid:number:1']];
		yield 'delimitador errado' => ['OBR1_ARQ_ZZ_ZZ_M3_A_0001.ifc', ['invalid:project:OBR1_ARQ_ZZ_ZZ_M3_A_0001', 'missing:originator:', 'missing:volume:', 'missing:level:', 'missing:type:', 'missing:discipline:', 'missing:number:']];
		yield 'ponto no meio do nome' => ['OBR1-ARQ-ZZ-ZZ-M3-A-0001.v2.ifc', ['invalid:number:0001.v2']];
	}

	/** @param list<string> $expected */
	#[DataProvider('names')]
	public function testNames(string $name, array $expected): void {
		$this->assertSame($expected, self::summary($this->validator->validate(NamingConvention::default('OBR1'), $name)));
	}

	public function testOptionalFieldsOnlyMayBeMissingAtTheEnd(): void {
		$c = new NamingConvention('_', [
			new NamingField('a', 'A', 'A', true, ['X']),
			new NamingField('b', 'B', 'B', false, [], 'digits', 2, 2),
			new NamingField('c', 'C', 'C', false, [], 'letters', 1, 3),
		]);
		$this->assertSame([], self::summary($this->validator->validate($c, 'X.ifc')));
		$this->assertSame([], self::summary($this->validator->validate($c, 'X_12.ifc')));
		$this->assertSame([], self::summary($this->validator->validate($c, 'X_12_AB.ifc')));
		$this->assertSame(['invalid:b:1'], self::summary($this->validator->validate($c, 'X_1_AB.ifc')));
		$this->assertSame(['invalid:b:'], self::summary($this->validator->validate($c, 'X__AB.ifc')));
	}

	public function testTheLastRequiredFieldMakesEarlierOptionalOnesRequiredInPractice(): void {
		$c = new NamingConvention('-', [
			new NamingField('a', 'A', 'A', false, [], 'digits', 1, 3),
			new NamingField('b', 'B', 'B', true, ['Z']),
		]);
		$this->assertSame(['missing:b:'], self::summary($this->validator->validate($c, '12.ifc')));
		$this->assertSame([], self::summary($this->validator->validate($c, '12-Z.ifc')));
	}

	/** @return iterable<string, array{NamingField, string, bool}> */
	public static function fields(): iterable {
		yield 'digits ok' => [new NamingField('n', 'N', 'N', true, [], 'digits', 2, 4), '123', true];
		yield 'digits letra' => [new NamingField('n', 'N', 'N', true, [], 'digits', 2, 4), '12a', false];
		yield 'digits longo' => [new NamingField('n', 'N', 'N', true, [], 'digits', 2, 4), '12345', false];
		yield 'letters ok' => [new NamingField('n', 'N', 'N', true, [], 'letters', 1, 4), 'aBc', true];
		yield 'letters número' => [new NamingField('n', 'N', 'N', true, [], 'letters', 1, 4), 'a1', false];
		yield 'alnum ok' => [new NamingField('n', 'N', 'N', true, [], 'alnum', 1, 4), 'a1B', true];
		yield 'upper_alnum minúscula' => [new NamingField('n', 'N', 'N', true, [], 'upper_alnum', 1, 4), 'a1', false];
		yield 'códigos exatos' => [new NamingField('n', 'N', 'N', true, ['AB', 'CD']), 'AB', true];
		yield 'códigos diferencia caixa' => [new NamingField('n', 'N', 'N', true, ['AB']), 'ab', false];
	}

	#[DataProvider('fields')]
	public function testFieldRules(NamingField $field, string $value, bool $ok): void {
		$this->assertSame($ok, $field->accepts($value));
	}

	/** @return iterable<string, array{array<mixed>}> */
	public static function badConfigs(): iterable {
		$f = ['key' => 'a', 'label_pt' => 'A', 'label_en' => 'A'];
		yield 'sem campos' => [['delimiter' => '-', 'fields' => []]];
		yield 'delimitador estranho' => [['delimiter' => '.', 'fields' => [$f]]];
		yield 'delimitador longo' => [['delimiter' => '--', 'fields' => [$f]]];
		yield 'chave com maiúscula' => [['delimiter' => '-', 'fields' => [['key' => 'Ab'] + $f]]];
		yield 'chave repetida' => [['delimiter' => '-', 'fields' => [$f, $f]]];
		yield 'sem rótulo' => [['delimiter' => '-', 'fields' => [['label_pt' => '', 'label_en' => ''] + $f]]];
		yield 'conjunto desconhecido' => [['delimiter' => '-', 'fields' => [$f + ['charset' => 'regex']]]];
		yield 'mínimo maior que o máximo' => [['delimiter' => '-', 'fields' => [$f + ['min' => 5, 'max' => 2]]]];
		yield 'máximo enorme' => [['delimiter' => '-', 'fields' => [$f + ['min' => 1, 'max' => 500]]]];
		yield 'código com delimitador' => [['delimiter' => '-', 'fields' => [$f + ['codes' => ['A-B']]]]];
		yield 'código com símbolo' => [['delimiter' => '-', 'fields' => [$f + ['codes' => ['A$']]]]];
		yield 'código vazio' => [['delimiter' => '-', 'fields' => [$f + ['codes' => ['']]]]];
		yield 'campos demais' => [['delimiter' => '-', 'fields' => array_map(static fn (int $i) => ['key' => 'k' . $i] + $f, range(1, 13))]];
		yield 'campo que não é lista' => [['delimiter' => '-', 'fields' => ['x']]];
	}

	/** @param array<mixed> $data */
	#[DataProvider('badConfigs')]
	public function testInvalidConfigurationsAreRefused(array $data): void {
		$this->expectException(InvalidArgumentException::class);
		NamingConvention::fromArray($data);
	}

	public function testConfigurationSurvivesAJsonRoundTrip(): void {
		$c = NamingConvention::default('OBR1');
		$back = NamingConvention::fromArray(json_decode((string)json_encode($c->toArray()), true));
		$this->assertEquals($c, $back);
	}

	public function testMessagesUseTheFieldLabelInTheReadersLanguage(): void {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text, array $p = []) => vsprintf($text, $p));
		$c = NamingConvention::default('OBR1');
		$messages = new NamingMessages();
		$err = new NamingError(NamingError::INVALID, 'type', 'ZZ');
		$pt = $messages->describe($err, $c, $l, 'pt_BR');
		$en = $messages->describe($err, $c, $l, 'en');
		$this->assertStringContainsString('"Tipo"', $pt['message']);
		$this->assertStringContainsString('"Type"', $en['message']);
		$this->assertStringContainsString('DR, M2, M3', $en['message']);
		$num = $messages->describe(new NamingError(NamingError::INVALID, 'number', '1'), $c, $l, 'en');
		$this->assertStringContainsString('4 characters', $num['message']);
		$this->assertSame('missing', $messages->describe(new NamingError(NamingError::MISSING, 'volume'), $c, $l, 'en')['kind']);
	}
}
