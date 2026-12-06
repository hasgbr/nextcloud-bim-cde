<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service\Bcf;

use OCA\BimCde\Service\Bcf\MentionParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MentionParserTest extends TestCase {
	/** @return array<string, array{0: string, 1: list<string>}> */
	public static function cases(): array {
		return [
			'simple' => ['Olá @ele1, veja isto', ['ele1']],
			'start of text' => ['@arq1 confere', ['arq1']],
			'two people, repeated once' => ['@a1 e @b2 e de novo @a1', ['a1', 'b2']],
			'quoted uid with space' => ['@"maria silva" ok', ['maria silva']],
			'e-mail is not a mention' => ['fale com ana@example.test', []],
			'after punctuation' => ['(@ele1) e "@arq1"', ['ele1', 'arq1']],
			'dots and dashes in uid' => ['@joao.silva-2 @x_y', ['joao.silva-2', 'x_y']],
			'empty' => ['', []],
			'lone at sign' => ['@ @', []],
			'no html interpretation' => ['<b>@ele1</b>', ['ele1']],
		];
	}

	/** @param list<string> $expected */
	#[DataProvider('cases')]
	public function testUids(string $text, array $expected): void {
		$this->assertSame($expected, MentionParser::uids($text));
	}

	public function testCapsTheNumberOfPeople(): void {
		$text = implode(' ', array_map(static fn (int $i) => '@u' . $i, range(1, 50)));
		$this->assertCount(MentionParser::MAX, MentionParser::uids($text));
	}
}
