<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Service;

use OCA\BimCde\Service\LegacyChangeScanner;
use OCP\Files\File;
use OCP\Files\Folder;
use PHPUnit\Framework\TestCase;

/** P.1: arquivos de obra legada alterados enquanto o app estava fora. */
final class LegacyChangeScannerTest extends TestCase {
	private function file(string $name, int $mtime): File {
		$f = $this->createMock(File::class);
		$f->method('getName')->willReturn($name);
		$f->method('getMTime')->willReturn($mtime);
		return $f;
	}

	/** @param list<\OCP\Files\Node> $children */
	private function folder(string $name, int $mtime, array $children, bool $mustNotOpen = false): Folder {
		$f = $this->createMock(Folder::class);
		$f->method('getName')->willReturn($name);
		$f->method('getMTime')->willReturn($mtime);
		if ($mustNotOpen) {
			$f->expects($this->never())->method('getDirectoryListing');
		} else {
			$f->method('getDirectoryListing')->willReturn($children);
		}
		return $f;
	}

	public function testListsOnlyWhatChangedAndFlagsReadOnlyAreas(): void {
		$root = $this->folder('', 200, [
			$this->folder('ELE', 150, [$this->file('a.ifc', 150), $this->file('velho.ifc', 10)]),
			$this->folder('Gestao', 180, [$this->file('ata.pdf', 180)]),
			$this->folder('Antigo', 50, [], true),
			$this->file('leia-me.txt', 120),
		]);
		$r = (new LegacyChangeScanner())->scan($root, 100, ['ELE/', '/ARQ']);
		self::assertSame(3, $r['total']);
		self::assertSame(2, $r['outsideTeams']);
		self::assertSame(
			[['Gestao/ata.pdf', false], ['leia-me.txt', false], ['ELE/a.ifc', true]],
			array_map(static fn (array $c) => [$c['path'], $c['teamArea']], $r['changed']),
		);
	}

	public function testTeamAreaMatchesWholeFolderNames(): void {
		self::assertTrue(LegacyChangeScanner::inTeamArea('ELE/x', ['ELE']));
		self::assertTrue(LegacyChangeScanner::inTeamArea('ELE', ['ELE']));
		self::assertFalse(LegacyChangeScanner::inTeamArea('ELETRICA/x', ['ELE']));
	}

	public function testTheListIsCappedButEverythingIsCounted(): void {
		$files = [];
		for ($i = 0; $i < LegacyChangeScanner::LIMIT + 5; $i++) {
			$files[] = $this->file("f$i.txt", 500);
		}
		$r = (new LegacyChangeScanner())->scan($this->folder('', 500, $files), 100, []);
		self::assertSame(LegacyChangeScanner::LIMIT + 5, $r['total']);
		self::assertCount(LegacyChangeScanner::LIMIT, $r['changed']);
	}
}
