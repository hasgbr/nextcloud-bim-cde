<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Ifc;

use OCA\BimCde\Ifc\StepHeader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StepHeaderTest extends TestCase {
	private static function file(string $schema, string $desc = "'ViewDefinition [CoordinationView]'", string $system = 'Autoria Exemplo 1.0'): string {
		return "ISO-10303-21;\nHEADER;\nFILE_DESCRIPTION(($desc),'2;1');\nFILE_NAME('modelo.ifc','2026-01-02T03:04:05',('Fulano de Tal'),('Empresa Exemplo'),'Preproc','$system','');\nFILE_SCHEMA(('$schema'));\nENDSEC;\nDATA;\n#1=IFCPROJECT('0',$,$,$,$,$,$,$,$);\nENDSEC;\nEND-ISO-10303-21;\n";
	}

	/** @return array<string, array{string, string}> */
	public static function schemas(): array {
		return [
			'2x3' => ['IFC2X3', 'IFC2X3'],
			'4' => ['IFC4', 'IFC4'],
			'4x3' => ['IFC4X3', 'IFC4X3'],
			'4x3 add2' => ['IFC4X3_ADD2', 'IFC4X3'],
			'4x3 rc' => ['IFC4X3_RC4', 'IFC4X3'],
			'lowercase' => ['ifc4', 'IFC4'],
			'4x1' => ['IFC4X1', 'IFC4X1'],
		];
	}

	#[DataProvider('schemas')]
	public function testReadsTheSchemaFamily(string $schema, string $family): void {
		$h = StepHeader::parse(self::file($schema));
		$this->assertNotNull($h);
		$this->assertSame([$family], $h['families']);
		$this->assertSame(strtoupper($schema), $h['schemas'][0]);
	}

	public function testReadsViewDefinitionAndSystemButNeverThePeople(): void {
		$h = StepHeader::parse(self::file('IFC4'));
		$this->assertSame(['ViewDefinition [CoordinationView]'], $h['descriptions']);
		$this->assertSame('Autoria Exemplo 1.0', $h['system']);
		$this->assertStringNotContainsString('Fulano', json_encode($h, JSON_THROW_ON_ERROR));
		$this->assertStringNotContainsString('Empresa', json_encode($h, JSON_THROW_ON_ERROR));
	}

	public function testSeveralSchemasAreKept(): void {
		$h = StepHeader::parse("ISO-10303-21;\nHEADER;\nFILE_SCHEMA(('IFC4','IFC4X3_ADD2'));\nENDSEC;\n");
		$this->assertSame(['IFC4', 'IFC4X3'], $h['families']);
	}

	public function testCommentsBomAndEscapedQuotes(): void {
		$text = "\xEF\xBB\xBF  /* gerado */ ISO-10303-21;\nHEADER;\n/* nada */FILE_DESCRIPTION(('It''s a view'),'2;1');\nFILE_SCHEMA(('IFC4'));\nENDSEC;";
		$h = StepHeader::parse($text);
		$this->assertSame(['IFC4'], $h['families']);
		$this->assertSame(["It's a view"], $h['descriptions']);
	}

	/** @return array<string, array{string}> */
	public static function notStep(): array {
		return [
			'empty' => [''],
			'text' => ['hello world'],
			'xml' => ['<?xml version="1.0"?><ifc/>'],
			'no header' => ["ISO-10303-21;\nDATA;\nENDSEC;"],
			'no schema' => ["ISO-10303-21;\nHEADER;\nFILE_NAME('a','b',(''),(''),'','','');\nENDSEC;"],
			'empty schema' => ["ISO-10303-21;\nHEADER;\nFILE_SCHEMA((''));\nENDSEC;"],
			'cut off' => ["ISO-10303-21;\nHEADER;\nFILE_SCHEMA(('IFC4'"],
			'unterminated string' => ["ISO-10303-21;\nHEADER;\nFILE_SCHEMA(('IFC4));\nENDSEC;"],
			'binary' => ["\x00\x01\x02\x03"],
		];
	}

	#[DataProvider('notStep')]
	public function testAnythingElseIsNull(string $text): void {
		$this->assertNull(StepHeader::parse($text));
	}

	public function testDeepNestingIsRefusedWithoutRecursingForever(): void {
		$this->assertNull(StepHeader::parse("ISO-10303-21;\nHEADER;\nFILE_SCHEMA(" . str_repeat('(', 5000) . "'IFC4'" . str_repeat(')', 5000) . ");\nENDSEC;"));
	}

	public function testFamily(): void {
		$this->assertSame('IFC4X3', StepHeader::family(' ifc4x3_add1 '));
		$this->assertSame('IFC2X3', StepHeader::family('IFC2X3'));
	}
}
