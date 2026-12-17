<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Model;

use InvalidArgumentException;
use OCA\BimCde\Model\ProjectTemplate;
use OCA\BimCde\Service\TemplateService;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectTemplateTest extends TestCase {
	private static function valid(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Resources/templates/iso-ptbr.json'), true);
	}

	public function testBundledTemplatesAreValid(): void {
		$l = $this->createMock(IL10N::class);
		$svc = new TemplateService($l);
		self::assertSame(['iso-en', 'iso-ptbr'], $svc->ids());
		foreach ($svc->ids() as $id) {
			$t = $svc->get($id);
			self::assertSame($id, $t->id);
			self::assertCount(4, $t->teams);
			self::assertSame($t->toArray(), ProjectTemplate::fromArray($t->toArray())->toArray());
		}
	}

	public function testLabelsAndStructuralPaths(): void {
		$t = ProjectTemplate::fromArray(self::valid());
		self::assertSame('Em andamento – ELE', $t->wipMountLabel('ELE'));
		self::assertSame('Equipe ELE', $t->teamGroupLabel('ELE'));
		$en = ProjectTemplate::fromArray(['language' => 'en'] + self::valid());
		foreach (\OCA\BimCde\Model\Role::cases() as $role) {
			self::assertNotSame('', $t->roleGroupLabel($role));
			self::assertStringStartsWith('Role ', $en->roleGroupLabel($role));
		}
		$paths = $t->structuralPaths(['ELE']);
		foreach (['Obra', 'WIP', '_STAGING', 'Obra/00_GESTAO', 'Obra/04_REFERENCIA', 'WIP/ELE', 'Obra/01_COMPARTILHADO/ELE', 'Obra/03_ARQUIVADO/ELE'] as $p) {
			self::assertContains($p, $paths);
		}
		self::assertNotContains('Obra/00_GESTAO/ELE', $paths);
	}

	/** @return array<string, array{callable(array): array}> */
	public static function invalid(): array {
		return [
			'sem áreas' => [static function (array $d) {
				unset($d['areas']);
				return $d;
			}],
			'área vazia' => [static function (array $d) {
				$d['areas']['mgmt'] = ' ';
				return $d;
			}],
			'área com barra' => [static function (array $d) {
				$d['areas']['mgmt'] = 'a/b';
				return $d;
			}],
			'área ..' => [static function (array $d) {
				$d['areas']['mgmt'] = '..';
				return $d;
			}],
			'áreas repetidas' => [static function (array $d) {
				$d['areas']['mgmt'] = $d['areas']['shared'];
				return $d;
			}],
			'root = wip' => [static function (array $d) {
				$d['wip'] = $d['root'];
				return $d;
			}],
			'espaço nas pontas' => [static function (array $d) {
				$d['root'] = ' Obra';
				return $d;
			}],
			'rótulo de montagem com barra' => [static function (array $d) {
				$d['mounts']['root'] = 'C/D';
				return $d;
			}],
			'wip sem {team}' => [static function (array $d) {
				$d['mounts']['wip'] = 'WIP';
				return $d;
			}],
			'grupo de equipe sem {team}' => [static function (array $d) {
				$d['groups']['team'] = 'Equipe';
				return $d;
			}],
			'equipe com código minúsculo' => [static function (array $d) {
				$d['teams'][0]['code'] = 'arq';
				return $d;
			}],
			'equipe repetida' => [static function (array $d) {
				$d['teams'][1]['code'] = $d['teams'][0]['code'];
				return $d;
			}],
			'equipe sem nome' => [static function (array $d) {
				$d['teams'][0]['name'] = '';
				return $d;
			}],
			'equipe não objeto' => [static function (array $d) {
				$d['teams'][] = 'X';
				return $d;
			}],
			'controle no nome' => [static function (array $d) {
				$d['staging'] = "_ST\tG";
				return $d;
			}],
		];
	}

	#[DataProvider('invalid')]
	public function testRejectsInvalid(callable $mutate): void {
		$this->expectException(InvalidArgumentException::class);
		ProjectTemplate::fromArray($mutate(self::valid()));
	}

	public function testNoTeamsIsAllowed(): void {
		$d = self::valid();
		unset($d['teams']);
		self::assertSame([], ProjectTemplate::fromArray($d)->teams);
	}
}
