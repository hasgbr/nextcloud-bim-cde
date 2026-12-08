<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Spreadsheet;

use InvalidArgumentException;
use OCA\BimCde\Spreadsheet\Xlsx;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class XlsxTest extends TestCase {
	public function testRoundTrip(): void {
		$rows = [['id', 'título', 'obs'], ['A-1', 'Planta <baixa> & "teto"', 'x'], ['A-2', "  espaço\ne quebra", 'ç']];
		$this->assertSame($rows, Xlsx::read(Xlsx::write($rows)));
		// células vazias no fim da linha não são gravadas, então a leitura devolve a linha mais curta
		$this->assertSame([['a']], Xlsx::read(Xlsx::write([['a', '', '']])));
	}

	public function testWrittenFileIsAValidZipWithSheet(): void {
		$bin = Xlsx::write([['a']], 'Entregas [x]');
		$this->assertStringStartsWith("PK\x03\x04", $bin);
		$tmp = tempnam(sys_get_temp_dir(), 'xt');
		file_put_contents($tmp, $bin);
		$zip = new ZipArchive();
		$this->assertTrue($zip->open($tmp));
		$this->assertNotFalse($zip->locateName('xl/worksheets/sheet1.xml'));
		$this->assertStringContainsString('name="Entregas  x "', (string)$zip->getFromName('xl/workbook.xml'));
		$zip->close();
		unlink($tmp);
	}

	public function testFormulasAreStoredAsPlainText(): void {
		$bin = Xlsx::write([['=1+1']]);
		$tmp = tempnam(sys_get_temp_dir(), 'xt');
		file_put_contents($tmp, $bin);
		$zip = new ZipArchive();
		$zip->open($tmp);
		$sheet = (string)$zip->getFromName('xl/worksheets/sheet1.xml');
		$zip->close();
		unlink($tmp);
		$this->assertStringNotContainsString('<f>', $sheet);
		$this->assertStringContainsString('t="inlineStr"', $sheet);
		$this->assertSame([['=1+1']], Xlsx::read($bin));
	}

	public function testControlCharactersAreStripped(): void {
		$this->assertSame([['ab']], Xlsx::read(Xlsx::write([["a\x00\x08b"]])));
	}

	public function testSparseColumnsKeepPosition(): void {
		$rows = [['a', '', 'c'], ['', 'x']];
		$this->assertSame([['a', '', 'c'], ['', 'x']], Xlsx::read(Xlsx::write($rows)));
	}

	public function testReadsSharedStringsAndNumbers(): void {
		$bin = $this->build([
			'xl/workbook.xml' => '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="S" sheetId="1" r:id="rId9"/></sheets></workbook>',
			'xl/_rels/workbook.xml.rels' => '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId9" Type="x" Target="worksheets/sheet7.xml"/></Relationships>',
			'xl/sharedStrings.xml' => '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si><t>Código</t></si><si><r><t>Plan</t></r><r><t>ta</t></r></si></sst>',
			'xl/worksheets/sheet7.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="C1" t="s"><v>1</v></c></row><row r="2"><c r="A2"><v>46000</v></c><c r="B2" t="b"><v>1</v></c></row></sheetData></worksheet>',
		]);
		$this->assertSame([['Código', '', 'Planta'], ['46000', '1']], Xlsx::read($bin));
	}

	public function testDoctypeIsRejected(): void {
		$bin = $this->build([
			'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "boom">]><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>',
		]);
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read($bin);
	}

	public function testDoctypeInUtf16IsRejected(): void {
		// em UTF-16 a busca de bytes por "<!DOCTYPE" não acharia nada: a codificação em si é recusada
		$xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE x [<!ENTITY a "boom">]><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>';
		$bin = $this->build(['xl/worksheets/sheet1.xml' => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8')]);
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read($bin);
	}

	public function testUnknownEncodingDeclarationIsRejected(): void {
		$bin = $this->build([
			'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-7"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData/></worksheet>',
		]);
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read($bin);
	}

	public function testNotAZipIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read('hello');
	}

	public function testTruncatedZipIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read(substr(Xlsx::write([['a']]), 0, 40));
	}

	public function testTooLargeIsRejected(): void {
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read("PK\x03\x04" . str_repeat('a', Xlsx::MAX_BYTES));
	}

	public function testMissingSheetIsRejected(): void {
		$bin = $this->build(['foo.txt' => 'x']);
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read($bin);
	}

	public function testTooManyColumnsIsRejected(): void {
		$cells = '';
		foreach (range(0, Xlsx::MAX_COLUMNS) as $i) {
			$cells .= '<c r="' . ($i < 26 ? chr(65 + $i) : 'A' . chr(65 + $i - 26)) . '1" t="inlineStr"><is><t>x</t></is></c>';
		}
		$bin = $this->build(['xl/worksheets/sheet1.xml' => '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">' . $cells . '</row></sheetData></worksheet>']);
		$this->expectException(InvalidArgumentException::class);
		Xlsx::read($bin);
	}

	/** @param array<string, string> $parts */
	private function build(array $parts): string {
		$tmp = tempnam(sys_get_temp_dir(), 'xb');
		$zip = new ZipArchive();
		$zip->open($tmp, ZipArchive::OVERWRITE);
		foreach ($parts as $path => $data) {
			$zip->addFromString($path, $data);
		}
		$zip->close();
		$bin = (string)file_get_contents($tmp);
		unlink($tmp);
		return $bin;
	}
}
