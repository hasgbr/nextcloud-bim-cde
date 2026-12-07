<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Spreadsheet;

use InvalidArgumentException;
use OCA\BimCde\Spreadsheet\Csv;
use PHPUnit\Framework\TestCase;

final class CsvTest extends TestCase {
	public function testRoundTripWithQuotesCommasAndNewlines(): void {
		$rows = [['id', 'title'], ['A-1', 'Planta, "baixa"'], ['A-2', "duas\nlinhas"], ['A-3', 'Ação ç']];
		$this->assertSame($rows, Csv::read(Csv::write($rows)));
	}

	public function testWriteStartsWithBomAndUsesCrlf(): void {
		$out = Csv::write([['a', 'b']]);
		$this->assertStringStartsWith("\xEF\xBB\xBF", $out);
		$this->assertStringEndsWith("a,b\r\n", $out);
	}

	/** @dataProvider formulas */
	public function testFormulaInjectionIsNeutralisedAndRestored(string $value): void {
		$written = Csv::write([[$value]]);
		$this->assertStringContainsString("'" . $value, $written);
		$this->assertSame([[$value]], Csv::read($written));
	}

	/** @return array<string, array{string}> */
	public static function formulas(): array {
		return ['equals' => ['=1+1'], 'plus' => ['+cmd'], 'minus' => ['-2'], 'at' => ['@SUM(A1)'], 'tab' => ["\tx"]];
	}

	public function testReadsSemicolonDelimitedAndWindows1252(): void {
		$csv = mb_convert_encoding("código;título\r\nA-1;Planta\r\n", 'Windows-1252', 'UTF-8');
		$this->assertSame([['código', 'título'], ['A-1', 'Planta']], Csv::read($csv));
	}

	public function testReadsTabDelimitedAndSkipsBlankLines(): void {
		$this->assertSame([['a', 'b'], ['1', '2']], Csv::read("a\tb\n\n \n1\t2\n"));
	}

	public function testDelimiterInsideQuotesDoesNotCount(): void {
		$this->assertSame([['a;b', 'c'], ['1', '2']], Csv::read("\"a;b\",c\n1,2\n"));
	}

	public function testUnterminatedQuoteIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Csv::read("a,\"b\n1,2");
	}

	public function testTooLargeIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Csv::read(str_repeat('a', Csv::MAX_BYTES + 1));
	}

	public function testTooManyRowsIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Csv::read(str_repeat("a,b\n", Csv::MAX_ROWS + 1));
	}

	public function testTooManyColumnsIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Csv::read(implode(',', array_fill(0, Csv::MAX_COLUMNS + 1, 'x')));
	}

	public function testLastLineWithoutNewline(): void {
		$this->assertSame([['a', 'b'], ['1', '2']], Csv::read("a,b\n1,2"));
	}
}
