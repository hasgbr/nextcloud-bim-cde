<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Bcf\Import;

use OCA\BimCde\Bcf\Import\BcfImportException;
use OCA\BimCde\Bcf\Import\BcfPackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Leitor seguro do zip (etapa 3.7): zip-slip, bomba de compressão, entidades XML e limites.
 */
class BcfPackageTest extends TestCase {
	/** @var list<string> */
	private array $tmp = [];

	protected function tearDown(): void {
		foreach ($this->tmp as $f) {
			@unlink($f);
		}
	}

	/** @param array<string, string> $entries */
	private function zip(array $entries): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'bcfpkg');
		$this->tmp[] = $path;
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path, ZipArchive::OVERWRITE));
		foreach ($entries as $name => $data) {
			$zip->addFromString($name, $data);
		}
		$zip->close();
		return $path;
	}

	private function kind(callable $f): string {
		try {
			$f();
		} catch (BcfImportException $e) {
			return $e->kind();
		}
		return 'none';
	}

	public function testOpensAValidPackageAndFindsEntriesIgnoringCase(): void {
		$pkg = BcfPackage::open($this->zip(['bcf.version' => '<Version/>', 'a/Markup.BCF' => '<Markup/>', 'a/' => '']));
		self::assertSame(['bcf.version', 'a/Markup.BCF'], $pkg->names());
		self::assertSame('a/Markup.BCF', $pkg->find('a/markup.bcf'));
		self::assertNull($pkg->find('nada'));
		self::assertSame('<Markup/>', $pkg->readXml('a/Markup.BCF'));
	}

	/** @return array<string, array{string}> */
	public static function unsafeNames(): array {
		return [
			'zip-slip' => ['../evil.txt'],
			'meio do caminho' => ['a/../../evil.txt'],
			'absoluto' => ['/etc/passwd'],
			'barra invertida' => ['..\\evil.txt'],
			'unidade' => ['C:/evil.txt'],
		];
	}

	#[DataProvider('unsafeNames')]
	public function testRejectsUnsafeEntryNames(string $name): void {
		$path = $this->zip(['bcf.version' => 'x', $name => 'x']);
		self::assertSame(BcfImportException::UNSAFE, $this->kind(fn () => BcfPackage::open($path)));
	}

	public function testNormalizeRejectsControlCharactersAndAcceptsPlainNames(): void {
		self::assertNull(BcfPackage::normalize("a\x00b"));
		self::assertNull(BcfPackage::normalize(''));
		self::assertSame('a/b/c.bcfv', BcfPackage::normalize('a\\b\\c.bcfv'));
		self::assertSame('x..y/z', BcfPackage::normalize('x..y/z'), 'dois pontos dentro de um nome não são ..');
	}

	public function testRejectsACompressionBomb(): void {
		// 8 MB de zeros comprimem a ~8 KB (razão ~1000+): passa do piso de 1 MB e da razão máxima
		$path = $this->zip(['bcf.version' => 'x', 'bomb.bin' => str_repeat("\0", 64 * 1024 * 1024)]);
		self::assertSame(BcfImportException::UNSAFE, $this->kind(fn () => BcfPackage::open($path)));
	}

	public function testRejectsFilesThatAreNotZipOrAreEmpty(): void {
		$text = (string)tempnam(sys_get_temp_dir(), 'bcfpkg');
		$this->tmp[] = $text;
		file_put_contents($text, 'isto não é um zip');
		self::assertSame(BcfImportException::NOT_A_ZIP, $this->kind(fn () => BcfPackage::open($text)));
		self::assertSame(BcfImportException::NOT_A_ZIP, $this->kind(fn () => BcfPackage::open('/nao/existe.bcfzip')));
		$onlyFolder = $this->zip(['pasta/' => '']);
		self::assertSame(BcfImportException::NOT_BCF, $this->kind(fn () => BcfPackage::open($onlyFolder)));
	}

	public function testReadEnforcesTheCeilingEvenWhenTheHeaderLies(): void {
		$pkg = BcfPackage::open($this->zip(['bcf.version' => 'x', 'big.bin' => str_repeat('A', 5000)]));
		self::assertSame(BcfImportException::TOO_LARGE, $this->kind(fn () => $pkg->read('big.bin', 1000)));
		self::assertSame(str_repeat('A', 5000), $pkg->read('big.bin', 5000));
		self::assertNull($pkg->read('nao-existe', 10));
	}

	public function testRefusesXmlWithDoctypeOrEntities(): void {
		$xxe = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><Markup>&x;</Markup>';
		$pkg = BcfPackage::open($this->zip(['bcf.version' => 'x', 'a/markup.bcf' => $xxe, 'b/markup.bcf' => "\xEF\xBB\xBF<Markup/>"]));
		self::assertSame(BcfImportException::UNSAFE, $this->kind(fn () => $pkg->readXml('a/markup.bcf')));
		self::assertSame('<Markup/>', $pkg->readXml('b/markup.bcf'), 'o BOM é retirado');
	}

	public function testRefusesXmlInUtf16OrUnknownEncodings(): void {
		// em UTF-16 a busca de bytes por "<!DOCTYPE" não acha nada: a codificação em si é recusada
		$doc = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE r [<!ENTITY x "aaaa">]><Markup>&x;</Markup>';
		$utf16 = mb_convert_encoding($doc, 'UTF-16LE', 'UTF-8');
		$pkg = BcfPackage::open($this->zip([
			'bcf.version' => 'x',
			'a/markup.bcf' => $utf16,
			'b/markup.bcf' => "\xFF\xFE" . $utf16,
			'c/markup.bcf' => "\xFE\xFF" . mb_convert_encoding($doc, 'UTF-16BE', 'UTF-8'),
			'd/markup.bcf' => '<?xml version="1.0" encoding="UTF-16"?><Markup/>',
			'e/markup.bcf' => '<?xml version="1.0" encoding="ISO-8859-1"?><Markup/>',
		]));
		foreach (['a', 'b', 'c', 'd'] as $dir) {
			self::assertSame(BcfImportException::UNSAFE, $this->kind(fn () => $pkg->readXml($dir . '/markup.bcf')), $dir);
		}
		self::assertStringContainsString('<Markup/>', (string)$pkg->readXml('e/markup.bcf'), 'ASCII-compatível passa');
	}

	/** Zip cujo cabeçalho declara 100 bytes para uma entrada de 50 000 (o tamanho declarado mente). */
	private function lyingZip(): string {
		$path = $this->zip(['bcf.version' => 'x', 'big.bin' => str_repeat('A', 50000)]);
		$d = (string)file_get_contents($path);
		foreach (["PK\x01\x02" => [46, 28, 24], "PK\x03\x04" => [30, 26, 22]] as $sig => [$nameAt, $lenAt, $sizeAt]) {
			for ($pos = 0; ($pos = strpos($d, $sig, $pos)) !== false; $pos += 4) {
				$len = unpack('v', substr($d, $pos + $lenAt, 2))[1];
				if (substr($d, $pos + $nameAt, $len) === 'big.bin') {
					$d = substr_replace($d, pack('V', 100), $pos + $sizeAt, 4);
				}
			}
		}
		file_put_contents($path, $d);
		return $path;
	}

	public function testRefusesAnEntryThatYieldsMoreThanItDeclared(): void {
		$pkg = BcfPackage::open($this->lyingZip());
		self::assertSame(BcfImportException::UNSAFE, $this->kind(fn () => $pkg->read('big.bin', 60000)));
	}

	public function testTotalBytesActuallyReadAreBudgeted(): void {
		$pkg = BcfPackage::open($this->zip(['bcf.version' => 'x', 'a.bin' => str_repeat('A', 5000)]));
		$consumed = new \ReflectionProperty($pkg, 'consumed');
		$consumed->setValue($pkg, BcfPackage::MAX_TOTAL_READ - 100);
		self::assertSame(BcfImportException::TOO_LARGE, $this->kind(fn () => $pkg->read('a.bin', 10000)));
	}
}
