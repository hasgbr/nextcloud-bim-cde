<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Bcf\Export;

use DOMDocument;
use OCA\BimCde\Bcf\Export\BcfXml;
use OCA\BimCde\Bcf\Export\BcfZipWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Cada XML gerado é validado contra os XSD oficiais do BCF-XML (baixados por
 * `dev/tools/fetch-bcf-xsd.sh`, fora do repositório): sem eles os testes de validação são pulados
 * localmente e o CI roda o download antes.
 */
class BcfZipWriterTest extends TestCase {
	private const XSD = __DIR__ . '/../../../contract/bcf-xsd/';
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
	private const T1 = '11111111-1111-4111-8111-111111111111';
	private const T2 = '22222222-2222-4222-8222-222222222222';
	private const VP3D = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
	private const VPPDF = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
	private const VPORTHO = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
	private const VPBARE = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

	/** @var list<string> */
	private array $tmp = [];

	protected function tearDown(): void {
		foreach ($this->tmp as $f) {
			@unlink($f);
		}
	}

	/** @return array<string, array{string}> */
	public static function versions(): array {
		return ['3.0' => [BcfXml::V30], '2.1' => [BcfXml::V21]];
	}

	private function png(): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'bcfpng');
		file_put_contents($path, (string)base64_decode(self::PNG));
		$this->tmp[] = $path;
		return $path;
	}

	/** @return array<string, mixed> */
	private function point(float $x, float $y, float $z): array {
		return ['x' => $x, 'y' => $y, 'z' => $z];
	}

	/** @return array{code: string, name: string, lists: array<string, list<string>>, topics: list<array<string, mixed>>} */
	private function bundle(): array {
		$full = [
			'guid' => strtoupper(self::T1), // a exportação põe em minúsculas
			'server_assigned_id' => 'OBR1-0001',
			'topic_type' => 'clash',
			'topic_status' => 'in_progress',
			'title' => "Pilar P3 colide com a viga\x01 V12",
			'priority' => 'high',
			'index' => 3,
			'labels' => ['ARQ', 'EST'],
			'creation_date' => '2026-12-01T10:00:00Z',
			'creation_author' => 'arq1',
			'modified_date' => '2026-12-02T11:00:00Z',
			'modified_author' => 'ele1',
			'assigned_to' => 'ele1',
			'stage' => 'Executivo',
			'description' => 'Descrição com <tag> & aspas "duplas".',
			'due_date' => '2026-12-20T00:00:00Z',
			'files' => [
				['file_id' => 5, 'visible' => true, 'ifc_project' => '2O2Fr$t4X7Zf8NOew3FLOH', 'filename' => 'modelo.ifc', 'date' => '2026-12-01T09:00:00Z'],
				['file_id' => null, 'visible' => false],
			],
			'document_references' => [
				['guid' => 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee', 'file_id' => 9, 'url' => null, 'description' => 'planta.pdf', 'visible' => true],
				['guid' => 'ffffffff-ffff-4fff-8fff-ffffffffffff', 'file_id' => null, 'url' => 'https://example.test/doc', 'description' => null, 'visible' => true],
				['guid' => '99999999-9999-4999-8999-999999999999', 'file_id' => null, 'url' => null, 'description' => null, 'visible' => false],
			],
			'related_topics' => [['related_topic_guid' => self::T2]],
		];
		$comments = [
			['guid' => '33333333-3333-4333-8333-333333333333', 'date' => '2026-12-01T12:00:00Z', 'author' => 'ele1', 'comment' => 'Vou verificar.', 'viewpoint_guid' => self::VP3D, 'modified_date' => '2026-12-01T13:00:00Z', 'modified_author' => 'ele1'],
			['guid' => '44444444-4444-4444-8444-444444444444', 'date' => '2026-12-01T14:00:00Z', 'author' => 'arq1', 'comment' => '', 'viewpoint_guid' => null, 'modified_date' => null, 'modified_author' => null],
		];
		$vps = [
			[
				'guid' => self::VP3D, 'index' => 0, 'kind' => '3d',
				'perspective_camera' => ['camera_view_point' => $this->point(10, 20, 5), 'camera_direction' => $this->point(0, 1, 0), 'camera_up_vector' => $this->point(0, 0, 1), 'field_of_view' => 75.0],
				'lines' => [['start_point' => $this->point(0, 0, 0), 'end_point' => $this->point(1, 1, 1)]],
				'clipping_planes' => [['location' => $this->point(0, 0, 3), 'direction' => $this->point(0, 0, -1)]],
				'components' => [
					'selection' => [['ifc_guid' => '2O2Fr$t4X7Zf8NOew3FLOH', 'originating_system' => 'Autoria', 'authoring_tool_id' => 'abc']],
					'visibility' => ['default_visibility' => false, 'exceptions' => [['ifc_guid' => '0000000000000000000001']], 'view_setup_hints' => ['spaces_visible' => true, 'openings_visible' => false]],
					'coloring' => [['color' => 'ff0000', 'components' => [['ifc_guid' => '0000000000000000000002']]]],
				],
				'snapshot' => ['snapshot_type' => 'png'], 'snapshot_path' => $this->png(), 'snapshot_type' => 'png',
			],
			[
				'guid' => self::VPORTHO, 'index' => 1, 'kind' => '3d',
				'orthogonal_camera' => ['camera_view_point' => $this->point(0, 0, 50), 'camera_direction' => $this->point(0, 0, -1), 'camera_up_vector' => $this->point(0, 1, 0), 'view_to_world_scale' => 12.5],
			],
			[
				'guid' => self::VPPDF, 'index' => 2, 'kind' => 'pdf', 'document_name' => 'planta.pdf',
				'pdf_markup' => ['file_id' => 9, 'page' => 2, 'rect' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5], 'shapes' => [['type' => 'pin', 'points' => [['x' => 0.2, 'y' => 0.2]], 'color' => 'FF0000']]],
				'snapshot' => ['snapshot_type' => 'png'], 'snapshot_path' => $this->png(), 'snapshot_type' => 'png',
			],
			['guid' => self::VPBARE, 'index' => 3, 'kind' => '3d'], // sem câmera: sai sem .bcfv
		];
		$minimal = [
			'guid' => self::T2, 'server_assigned_id' => 'OBR1-0002', 'topic_type' => null, 'topic_status' => null, 'title' => 'Mínimo',
			'priority' => null, 'labels' => [], 'creation_date' => '2026-12-03T10:00:00Z', 'creation_author' => 'sememail',
			'modified_author' => null, 'assigned_to' => null, 'stage' => null, 'description' => null, 'due_date' => null,
			'files' => [], 'document_references' => [], 'related_topics' => [],
		];
		return [
			'code' => 'OBR1', 'name' => 'Obra Exemplo',
			'lists' => ['topic_type' => ['clash', 'question'], 'topic_status' => ['open', 'closed'], 'priority' => ['low', 'high'], 'topic_label' => ['ARQ', 'EST'], 'stage' => ['Executivo']],
			'topics' => [
				['topic' => $full, 'comments' => $comments, 'viewpoints' => $vps],
				['topic' => $minimal, 'comments' => [], 'viewpoints' => []],
			],
		];
	}

	private function export(string $version): string {
		$path = (string)tempnam(sys_get_temp_dir(), 'bcfzip');
		$this->tmp[] = $path;
		(new BcfZipWriter())->write($path, $version, $this->bundle(), static fn (string $u): string => $u === 'sememail' ? 'sememail' : $u . '@example.test');
		return $path;
	}

	private function validate(string $xml, string $version, string $xsd): void {
		$file = self::XSD . $version . '/' . $xsd;
		if (!is_file($file)) {
			self::markTestSkipped('Rode dev/tools/fetch-bcf-xsd.sh para baixar os XSD do BCF-XML.');
		}
		$doc = new DOMDocument();
		self::assertTrue($doc->loadXML($xml), 'XML mal formado');
		$previous = libxml_use_internal_errors(true);
		$ok = $doc->schemaValidate($file);
		$errors = array_map(static fn ($e): string => trim($e->message) . ' (linha ' . $e->line . ')', libxml_get_errors());
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
		self::assertTrue($ok, "$xsd inválido:\n" . implode("\n", $errors) . "\n" . $xml);
	}

	#[DataProvider('versions')]
	public function testEveryXmlValidatesAgainstTheOfficialSchemas(string $version): void {
		$zip = new ZipArchive();
		self::assertTrue($zip->open($this->export($version)));
		$checked = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			$xml = (string)$zip->getFromIndex($i);
			$xsd = match (true) {
				$name === 'bcf.version' => 'version.xsd',
				$name === 'project.bcfp' => 'project.xsd',
				$name === 'extensions.xml' => 'extensions.xsd',
				str_ends_with($name, '/markup.bcf') => 'markup.xsd',
				str_ends_with($name, '.bcfv') => 'visinfo.xsd',
				default => null,
			};
			if ($xsd !== null) {
				$this->validate($xml, $version, $xsd);
				$checked++;
			}
		}
		// version, project, [extensions], 2 markup, 2 bcfv (perspectiva e ortogonal)
		self::assertSame($version === BcfXml::V30 ? 7 : 6, $checked);
		$zip->close();
	}

	#[DataProvider('versions')]
	public function testArchiveLayout(string $version): void {
		$zip = new ZipArchive();
		self::assertTrue($zip->open($this->export($version)));
		$names = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$names[] = (string)$zip->getNameIndex($i);
		}
		foreach ($names as $n) {
			self::assertDoesNotMatchRegularExpression('#(^/|\.\.|\\\\)#', $n, 'nome perigoso no zip');
		}
		$t1 = self::T1;
		self::assertContains('bcf.version', $names);
		self::assertContains('project.bcfp', $names);
		self::assertContains("$t1/markup.bcf", $names);
		self::assertContains("$t1/" . self::VP3D . '.bcfv', $names);
		self::assertContains("$t1/" . self::VP3D . '.png', $names);
		self::assertContains("$t1/" . self::VPORTHO . '.bcfv', $names);
		self::assertContains("$t1/" . self::VPPDF . '.png', $names);
		self::assertContains("$t1/" . BcfZipWriter::PDF_MARKUP_FILE, $names);
		self::assertNotContains("$t1/" . self::VPPDF . '.bcfv', $names, 'ponto de vista de PDF não tem .bcfv');
		self::assertNotContains("$t1/" . self::VPBARE . '.bcfv', $names, 'sem câmera não há .bcfv');
		self::assertSame($version === BcfXml::V30, in_array('extensions.xml', $names, true));
		self::assertStringContainsString('VersionId="' . $version . '"', (string)$zip->getFromName('bcf.version'));

		$json = json_decode((string)$zip->getFromName("$t1/" . BcfZipWriter::PDF_MARKUP_FILE), true);
		self::assertSame('bimcde-pdf-markup', $json['format']);
		self::assertSame(self::VPPDF, $json['markups'][0]['viewpoint_guid']);
		self::assertSame('planta.pdf', $json['markups'][0]['document']);
		self::assertSame(2, $json['markups'][0]['pdf_markup']['page']);
		$zip->close();
	}

	public function testMarkupContentIn30(): void {
		$zip = new ZipArchive();
		$zip->open($this->export(BcfXml::V30));
		$xml = (string)$zip->getFromName(self::T1 . '/markup.bcf');
		self::assertStringContainsString('Guid="' . self::T1 . '"', $xml, 'GUID em minúsculas');
		self::assertStringContainsString('ServerAssignedId="OBR1-0001"', $xml);
		self::assertStringContainsString('<CreationAuthor>arq1@example.test</CreationAuthor>', $xml);
		self::assertStringContainsString('Pilar P3 colide com a viga V12', $xml, 'caractere de controle removido');
		self::assertStringContainsString('&lt;tag&gt;', $xml);
		self::assertStringContainsString('<Description>planta.pdf</Description>', $xml);
		self::assertStringContainsString('<Url>https://example.test/doc</Url>', $xml);
		self::assertStringNotContainsString('99999999-9999', $xml, 'referência invisível ao usuário não sai');
		self::assertSame(1, substr_count($xml, '<File '), 'arquivo invisível não sai');
		self::assertStringContainsString('<RelatedTopic Guid="' . self::T2 . '"/>', $xml);
		$ext = (string)$zip->getFromName('extensions.xml');
		self::assertStringContainsString('<User>ele1@example.test</User>', $ext);
		self::assertStringContainsString('<TopicType>clash</TopicType>', $ext);
		$min = (string)$zip->getFromName(self::T2 . '/markup.bcf');
		self::assertStringContainsString('TopicType="comment"', $min, 'tipo ausente vira o padrão (a 3.0 o exige)');
		self::assertStringContainsString('TopicStatus="open"', $min);
		$zip->close();
	}

	public function testMarkupContentIn21(): void {
		$zip = new ZipArchive();
		$zip->open($this->export(BcfXml::V21));
		$xml = (string)$zip->getFromName(self::T1 . '/markup.bcf');
		self::assertStringNotContainsString('ServerAssignedId', $xml);
		self::assertSame(2, substr_count($xml, '<Labels>'), 'na 2.1 cada rótulo é um elemento Labels');
		self::assertSame(2, substr_count($xml, '<Comment Guid'), 'comentários são irmãos de Topic');
		self::assertSame(4, substr_count($xml, '<Viewpoints Guid'));
		$vp = (string)$zip->getFromName(self::T1 . '/' . self::VP3D . '.bcfv');
		self::assertStringContainsString('<FieldOfView>60</FieldOfView>', $vp, 'campo de visão fica entre 45 e 60 na 2.1');
		self::assertStringNotContainsString('AspectRatio', $vp);
		$zip->close();
	}

	public function testPerspectiveAspectRatioComesFromTheImage(): void {
		$zip = new ZipArchive();
		$zip->open($this->export(BcfXml::V30));
		$vp = (string)$zip->getFromName(self::T1 . '/' . self::VP3D . '.bcfv');
		self::assertStringContainsString('<AspectRatio>1</AspectRatio>', $vp, 'PNG de 1x1');
		self::assertStringContainsString('<FieldOfView>75</FieldOfView>', $vp);
		self::assertStringContainsString('Color="FF0000"', $vp);
		$ortho = (string)$zip->getFromName(self::T1 . '/' . self::VPORTHO . '.bcfv');
		self::assertStringContainsString('<AspectRatio>1.777777778</AspectRatio>', $ortho, 'sem imagem: 16:9');
		$zip->close();
	}

	public function testNumberFormatting(): void {
		self::assertSame('0', BcfXml::num(-0.0));
		self::assertSame('1.5', BcfXml::num(1.5));
		self::assertSame('0.000000001', BcfXml::num(1.0e-9));
		self::assertSame('0', BcfXml::num(1.0e-12));
		self::assertSame('-2', BcfXml::num(-2.0));
		self::assertSame('0', BcfXml::num(NAN));
	}

	public function testRejectsUnknownVersion(): void {
		$this->expectException(\RuntimeException::class);
		(new BcfZipWriter())->write((string)tempnam(sys_get_temp_dir(), 'x'), '9.9', ['code' => 'A', 'name' => 'A', 'lists' => [], 'topics' => []], static fn (string $u): string => $u);
	}

	public function testControlOnlyTextNeverProducesEmptyElementsTheXsdRejects(): void {
		$topic = ['guid' => self::T1, 'server_assigned_id' => 'OBR1-0001', 'topic_type' => 'comment', 'topic_status' => 'open', 'title' => "\x01", 'priority' => '   ', 'labels' => [' ', "\x02", 'ok'], 'creation_date' => '2026-03-01T10:00:00Z', 'creation_author' => 'a', 'description' => "  \n", 'document_references' => [['guid' => self::VPPDF, 'url' => 'https://example.test/x', 'description' => null, 'visible' => true]]];
		$comments = [['guid' => self::VPORTHO, 'date' => '2026-03-01T10:00:00Z', 'author' => 'a', 'comment' => "\x02\x03", 'viewpoint_guid' => null]];
		foreach (['3.0', '2.1'] as $version) {
			$xml = BcfXml::markup($version, $topic, $comments, [], static fn (string $u): string => $u);
			self::assertStringContainsString('<Title>(untitled)</Title>', $xml, $version);
			self::assertStringNotContainsString('<Priority', $xml, $version);
			self::assertStringNotContainsString('<Description>', $xml, $version);
			self::assertSame(1, substr_count($xml, '>ok<'), $version . ': só o rótulo com texto sai');
			$this->validate($xml, $version, 'markup.xsd');
		}
		self::assertStringContainsString('isExternal="true"', BcfXml::markup('2.1', $topic, [], [], static fn (string $u): string => $u), 'uma URL não está dentro do zip');
	}

	public function testStreamsTopicsFromAGeneratorAndEnforcesTheByteBudget(): void {
		$path = (string)tempnam(sys_get_temp_dir(), 'bcfw');
		$this->tmp[] = $path;
		$bundle = $this->bundle();
		$gen = (static function () use ($bundle): \Generator {
			yield from $bundle['topics'];
		})();
		(new BcfZipWriter())->write($path, '3.0', ['topics' => $gen] + $bundle, static fn (string $u): string => $u);
		$zip = new ZipArchive();
		self::assertTrue($zip->open($path));
		self::assertNotFalse($zip->locateName('extensions.xml'));
		$zip->close();

		// com um teto de 2 KB o mesmo pacote estoura (e os arquivos temporários não ficam para trás)
		$before = count(glob(sys_get_temp_dir() . '/bcfx*') ?: []);
		try {
			(new BcfZipWriter(2048))->write($path, '3.0', $bundle, static fn (string $u): string => $u);
			self::fail('deveria passar do teto');
		} catch (\LengthException) {
		}
		self::assertSame($before, count(glob(sys_get_temp_dir() . '/bcfx*') ?: []));
	}
}
