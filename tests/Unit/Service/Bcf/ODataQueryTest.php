<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service\Bcf;

use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Service\Bcf\ODataQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ODataQueryTest extends TestCase {
	public function testEmptyFilterMeansNoConditions(): void {
		self::assertSame(['conditions' => [], 'labels' => []], ODataQuery::parseFilter(null));
		self::assertSame(['conditions' => [], 'labels' => []], ODataQuery::parseFilter('  '));
	}

	public function testEqualityAndLabels(): void {
		$r = ODataQuery::parseFilter("topic_status eq 'open' AND assigned_to ne 'ele1' and labels/any(l:l eq 'estrutura') and priority eq null");
		self::assertSame([
			['field' => 'topic_status', 'op' => 'eq', 'value' => 'open'],
			['field' => 'assigned_to', 'op' => 'ne', 'value' => 'ele1'],
			['field' => 'priority', 'op' => 'eq', 'value' => null],
		], $r['conditions']);
		self::assertSame(['estrutura'], $r['labels']);
	}

	public function testQuotedValuesMayContainAndOrAndEscapedQuotes(): void {
		$r = ODataQuery::parseFilter("title eq 'lajes and vigas or pilares' and stage eq 'it''s'");
		self::assertSame('lajes and vigas or pilares', $r['conditions'][0]['value']);
		self::assertSame("it's", $r['conditions'][1]['value']);
	}

	public function testDates(): void {
		$r = ODataQuery::parseFilter("creation_date gt 2026-12-01T10:00:00Z and due_date le '2026-12-31' and modified_date ge 2026-12-01T10:00:00-03:00");
		self::assertSame(gmmktime(10, 0, 0, 12, 1, 2026), $r['conditions'][0]['value']);
		self::assertSame(gmmktime(0, 0, 0, 12, 31, 2026), $r['conditions'][1]['value']);
		self::assertSame(gmmktime(13, 0, 0, 12, 1, 2026), $r['conditions'][2]['value']);
	}

	/** @return array<string, array{string}> */
	public static function bad(): array {
		return [
			'campo desconhecido' => ["password eq 'x'"],
			'or' => ["topic_status eq 'open' or topic_status eq 'closed'"],
			'not' => ["not topic_status eq 'open'"],
			'sem aspas' => ['topic_status eq open'],
			'aspas abertas' => ["topic_status eq 'open"],
			'parêntese solto' => ["labels/any(l:l eq 'x'"],
			'operador de ordem em texto' => ["title gt 'a'"],
			'data inválida' => ['creation_date gt 2026-13-45'],
			'data com lixo' => ["creation_date gt 2026-12-01'; drop table"],
			'injeção' => ["topic_status eq 'x' ; select * from oc_users"],
			'vazio entre and' => ["topic_status eq 'a' and  and priority eq 'b'"],
			'null com gt' => ['due_date gt null'],
			'subfunção' => ["contains(title,'x')"],
			'função desconhecida em labels' => ["labels/all(l:l eq 'x')"],
			'muito longo' => [str_repeat("title eq 'a' and ", 100) . "title eq 'a'"],
		];
	}

	#[DataProvider('bad')]
	public function testMalformedFiltersAreRejected(string $filter): void {
		$this->expectException(ODataException::class);
		ODataQuery::parseFilter($filter);
	}

	public function testOrderBy(): void {
		self::assertSame([['field' => 'creation_date', 'dir' => 'DESC']], ODataQuery::parseOrderBy(null));
		self::assertSame([['field' => 'priority', 'dir' => 'ASC'], ['field' => 'due_date', 'dir' => 'DESC']], ODataQuery::parseOrderBy('priority, due_date DESC'));
	}

	/** @return array<string, array{string}> */
	public static function badOrder(): array {
		return ['campo' => ['password'], 'direção' => ['title sideways'], 'sql' => ['title; drop table x'], 'muitos' => ['title,stage,priority,due_date']];
	}

	#[DataProvider('badOrder')]
	public function testMalformedOrderByIsRejected(string $order): void {
		$this->expectException(ODataException::class);
		ODataQuery::parseOrderBy($order);
	}

	public function testTopAndSkip(): void {
		self::assertSame(100, ODataQuery::top(null));
		self::assertSame(5, ODataQuery::top('5'));
		self::assertSame(500, ODataQuery::top('500'));
		self::assertSame(0, ODataQuery::skip(null));
		self::assertSame(40, ODataQuery::skip('40'));
		foreach (['0', '501', '-1', 'x', '1e3'] as $bad) {
			try {
				ODataQuery::top($bad);
				self::fail("top $bad");
			} catch (ODataException) {
				self::assertTrue(true);
			}
		}
		$this->expectException(ODataException::class);
		ODataQuery::skip('-1');
	}
}
