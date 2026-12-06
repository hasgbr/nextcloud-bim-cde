<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Bcf\Import;

use OCA\BimCde\Bcf\Import\BcfPackage;
use OCA\BimCde\Bcf\Import\BcfReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Todos os arquivos de teste oficiais do BCF-XML (baixados por `dev/tools/fetch-bcf-testcases.sh`;
 * não ficam no repositório): nenhum pode dar exceção, e as contagens de apontamentos e comentários
 * têm de bater com as do XML, contadas aqui por um caminho independente do leitor.
 */
class BcfCorpusTest extends TestCase {
	private const DIR = __DIR__ . '/../../../contract/bcf-testcases';

	/** @return array<string, array{string}> */
	public static function files(): array {
		$out = [];
		foreach (glob(self::DIR . '/*/*') ?: [] as $f) {
			$out[basename(dirname($f)) . '/' . basename($f)] = [$f];
		}
		return $out ?: ['sem corpus' => ['']];
	}

	/** @param string $file */
	#[\PHPUnit\Framework\Attributes\DataProvider('files')]
	public function testEveryOfficialCaseImportsWithTheRightCounts(string $file): void {
		if ($file === '') {
			self::markTestSkipped('Casos de teste do BCF-XML não baixados (dev/tools/fetch-bcf-testcases.sh).');
		}
		$result = BcfReader::read(BcfPackage::open($file));

		$zip = new ZipArchive();
		self::assertTrue($zip->open($file, ZipArchive::RDONLY));
		$topics = 0;
		$comments = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			if (strcasecmp(basename($name), 'markup.bcf') === 0) {
				$topics++;
				$comments += preg_match_all('/<Comment\b[^>]*\bGuid=/', (string)$zip->getFromIndex($i));
			}
		}
		self::assertCount($topics, $result['topics'], 'tópicos');
		self::assertSame($comments, array_sum(array_map(static fn (array $t): int => count($t['comments']), $result['topics'])), 'comentários');
		foreach ($result['topics'] as $t) {
			self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $t['guid']);
			self::assertNotSame('', $t['title']);
		}
	}
}
