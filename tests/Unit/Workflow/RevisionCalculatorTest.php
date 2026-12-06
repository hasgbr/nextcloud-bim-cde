<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Workflow;

use InvalidArgumentException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Workflow\RevisionCalculator;
use OCA\BimCde\Workflow\StateFormatter;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RevisionCalculatorTest extends TestCase {
	private RevisionCalculator $calc;
	private StateFormatter $fmt;

	protected function setUp(): void {
		$this->calc = new RevisionCalculator();
		$this->fmt = new StateFormatter();
	}

	/** @param array<string, string> $letters */
	private function l10n(array $letters): IL10N {
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(static fn (string $text) => $letters[$text] ?? $text);
		return $l;
	}

	/** Percorre o ciclo E → C01 → C02.01 → C02.02 → C02 → P01 → C03 → P02 e devolve os retratos. */
	private function cycle(): array {
		$s = new RevisionState();
		$out = [$s];
		$out[] = $s = $this->calc->share($s);          // C01
		$out[] = $s = $this->calc->newWipVersion($s);  // C02.01
		$out[] = $s = $this->calc->newWipVersion($s);  // C02.02
		$out[] = $s = $this->calc->share($s);          // C02
		$out[] = $s = $this->calc->publish($s);        // P01
		$out[] = $s = $this->calc->share($s);          // C03
		$out[] = $this->calc->publish($s);             // P02
		return $out;
	}

	public function testTheNumbersFollowTheCycle(): void {
		$states = $this->cycle();
		$this->assertSame(
			['wip', 'shared', 'wip', 'wip', 'shared', 'published', 'shared', 'published'],
			array_map(static fn (RevisionState $s) => $s->state->value, $states),
		);
		$last = $states[7];
		$this->assertSame([3, 2, 0], [$last->sharedRev, $last->publishedRev, $last->wipVersion]);
		// sharing resets the WIP version, a new WIP version never touches the revisions
		$this->assertSame(0, $states[4]->wipVersion);
		$this->assertSame([1, 0, 2], [$states[3]->sharedRev, $states[3]->publishedRev, $states[3]->wipVersion]);
	}

	public function testPortugueseCodes(): void {
		$l = $this->l10n(['state-letter:wip' => 'E', 'state-letter:shared' => 'C', 'state-letter:published' => 'P', 'state-letter:archived' => 'A']);
		$this->assertSame(
			['E', 'C01', 'C02.01', 'C02.02', 'C02', 'P01', 'C03', 'P02'],
			array_map(fn (RevisionState $s) => $this->fmt->code($s, $l), $this->cycle()),
		);
	}

	public function testEnglishCodesFallBackWhenTheLanguageDoesNotTranslate(): void {
		$this->assertSame(
			['W', 'S01', 'S02.01', 'S02.02', 'S02', 'P01', 'S03', 'P02'],
			array_map(fn (RevisionState $s) => $this->fmt->code($s, $this->l10n([])), $this->cycle()),
		);
	}

	public function testLabelJoinsCodeAndName(): void {
		$l = $this->l10n(['state-letter:shared' => 'C', 'Shared' => 'Compartilhado']);
		$this->assertSame('C02 — Compartilhado', $this->fmt->label(new RevisionState(ContainerState::Shared, 2), $l));
	}

	public function testPublishNeedsASharedRevision(): void {
		$this->expectException(InvalidArgumentException::class);
		$this->calc->publish(new RevisionState());
	}

	public function testArchiveKeepsTheNumbersAndRemembersTheRevision(): void {
		$published = $this->cycle()[7]; // P02, shared 3
		$a = $this->calc->archive($published);
		$this->assertSame(ContainerState::Archived, $a->state);
		$this->assertSame([3, 2, 2], [$a->sharedRev, $a->publishedRev, $a->archivedRev]);
		$this->assertSame('A02', $this->fmt->code($a, $this->l10n([])));
		$this->assertSame(3, $this->calc->archive($this->cycle()[6])->archivedRev); // arquivado a partir de C03
		$this->assertSame('A00', $this->fmt->code($this->calc->archive(new RevisionState()), $this->l10n([]))); // a partir do WIP
	}

	/** @return iterable<string, array{string}> */
	public static function archivedIsReadOnly(): iterable {
		yield 'nova versão' => ['newWipVersion'];
		yield 'compartilhar' => ['share'];
		yield 'publicar' => ['publish'];
		yield 'arquivar de novo' => ['archive'];
	}

	#[DataProvider('archivedIsReadOnly')]
	public function testAnArchivedContainerCannotChange(string $op): void {
		$archived = $this->calc->archive($this->cycle()[7]);
		$this->expectException(InvalidArgumentException::class);
		$this->calc->$op($archived);
	}
}
