<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Bcf\Import;

use OCA\BimCde\Bcf\Import\BcfImportException;
use OCA\BimCde\Bcf\Import\BcfPackage;
use OCA\BimCde\Bcf\Import\BcfReader;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/**
 * Leitor de BCF-XML (etapa 3.7) com pacotes montados à mão: as diferenças entre 3.0 e 2.1 e a
 * tolerância a campos malformados.
 */
class BcfReaderTest extends TestCase {
	private const T = '11111111-1111-4111-8111-111111111111';
	private const C = '22222222-2222-4222-8222-222222222222';
	private const V = '33333333-3333-4333-8333-333333333333';
	private const IFC = '2O2Fr$t4X7Zf8NOew3FLOH';

	/** @var list<string> */
	private array $tmp = [];

	protected function tearDown(): void {
		foreach ($this->tmp as $f) {
			@unlink($f);
		}
	}

	/** @param array<string, string> $entries */
	private function read(array $entries): array {
		$path = (string)tempnam(sys_get_temp_dir(), 'bcfrd');
		$this->tmp[] = $path;
		$zip = new ZipArchive();
		$zip->open($path, ZipArchive::OVERWRITE);
		foreach ($entries as $n => $d) {
			$zip->addFromString($n, $d);
		}
		$zip->close();
		return BcfReader::read(BcfPackage::open($path));
	}

	private static function camera(): string {
		return '<PerspectiveCamera><CameraViewPoint><X>1</X><Y>2</Y><Z>3</Z></CameraViewPoint><CameraDirection><X>0</X><Y>1</Y><Z>0</Z></CameraDirection><CameraUpVector><X>0</X><Y>0</Y><Z>1</Z></CameraUpVector><FieldOfView>60</FieldOfView></PerspectiveCamera>';
	}

	private static function bcfv(): string {
		return '<VisualizationInfo Guid="' . self::V . '"><Components><Selection><Component IfcGuid="' . self::IFC . '"><OriginatingSystem>Tool</OriginatingSystem></Component><Component IfcGuid="curto"/></Selection>'
			. '<Visibility DefaultVisibility="true"><Exceptions><Component IfcGuid="' . self::IFC . '"/></Exceptions><ViewSetupHints SpacesVisible="true"/></Visibility></Components>'
			. self::camera() . '</VisualizationInfo>';
	}

	public function testReadsBcf30(): void {
		$markup = '<Markup><Topic Guid="' . self::T . '" TopicType="Clash" TopicStatus="In Progress" ServerAssignedId="7">'
			. '<Title>Viga cruza o duto</Title><Priority>High</Priority><CreationDate>2026-03-01T10:00:00Z</CreationDate><CreationAuthor>ana@example.test</CreationAuthor>'
			. '<DueDate>2026-04-01T00:00:00Z</DueDate><AssignedTo>bia@example.test</AssignedTo><Description>Texto</Description>'
			. '<Labels><Label>estrutura</Label><Label>urgente</Label></Labels>'
			. '<DocumentReferences><DocumentReference Guid="' . self::C . '"><Url>https://example.test/doc.pdf</Url><Description>Doc</Description></DocumentReference></DocumentReferences>'
			. '<RelatedTopics><RelatedTopic Guid="44444444-4444-4444-8444-444444444444"/></RelatedTopics>'
			. '<Comments><Comment Guid="' . self::C . '"><Date>2026-03-02T09:00:00-03:00</Date><Author>bia@example.test</Author><Comment>Vou ver</Comment><Viewpoint Guid="' . self::V . '"/></Comment></Comments>'
			. '<Viewpoints><ViewPoint Guid="' . self::V . '"><Viewpoint>' . self::V . '.bcfv</Viewpoint><Snapshot>' . self::V . '.png</Snapshot></ViewPoint></Viewpoints>'
			. '</Topic></Markup>';
		$r = $this->read([
			'bcf.version' => '<Version VersionId="3.0"/>',
			self::T . '/markup.bcf' => $markup,
			self::T . '/' . self::V . '.bcfv' => self::bcfv(),
			self::T . '/' . self::V . '.png' => 'png',
		]);
		self::assertSame('3.0', $r['version']);
		self::assertCount(1, $r['topics']);
		$t = $r['topics'][0];
		self::assertSame(self::T, $t['guid']);
		self::assertSame('Clash', $t['topic_type']);
		self::assertSame('In Progress', $t['topic_status']);
		self::assertSame('Viga cruza o duto', $t['title']);
		self::assertSame(['estrutura', 'urgente'], $t['labels']);
		self::assertSame('ana@example.test', $t['creation_author']);
		self::assertSame(gmmktime(10, 0, 0, 3, 1, 2026), $t['creation_date']);
		self::assertSame('https://example.test/doc.pdf', $t['document_references'][0]['url']);
		self::assertSame(['44444444-4444-4444-8444-444444444444'], $t['related']);
		self::assertSame(gmmktime(12, 0, 0, 3, 2, 2026), $t['comments'][0]['date'], 'o fuso é convertido para UTC');
		self::assertSame(self::V, $t['comments'][0]['viewpoint_guid']);
		$vp = $t['viewpoints'][0];
		self::assertSame(self::V, $vp['guid']);
		self::assertSame(self::T . '/' . self::V . '.png', $vp['snapshot_entry']);
		self::assertSame(60.0, (float)$vp['viewpoint']['perspective_camera']['field_of_view']);
		self::assertSame([['ifc_guid' => self::IFC, 'originating_system' => 'Tool']], $vp['viewpoint']['components']['selection'], 'o componente de GUID inválido é descartado');
		self::assertTrue($vp['viewpoint']['components']['visibility']['view_setup_hints']['spaces_visible']);
		self::assertNotEmpty(array_filter($r['warnings'], static fn (string $w): bool => str_contains($w, 'IFC GUID')));
	}

	public function testReadsBcf21WithSiblingCommentsAndRepeatedLabels(): void {
		$markup = '<Markup><Header><File IfcProject="0J$yPqHBD12v72Y4QAuyvq" isExternal="true"><Filename>Modelo.ifc</Filename><Date>2026-01-01T00:00:00</Date><Reference>https://example.test/m.ifc</Reference></File></Header>'
			. '<Topic Guid="' . self::T . '" TopicType="Issue" TopicStatus="Open"><Title>Antigo</Title><Labels>a</Labels><Labels>b</Labels><CreationDate>2026-03-01T10:00:00</CreationDate><CreationAuthor>ana@example.test</CreationAuthor>'
			. '<DocumentReference isExternal="false"><ReferencedDocument>https://example.test/x.pdf</ReferencedDocument><Description>X</Description></DocumentReference>'
			. '<RelatedTopic Guid="44444444-4444-4444-8444-444444444444"/></Topic>'
			. '<Comment Guid="' . self::C . '"><Date>2026-03-02T09:00:00</Date><Author>bia@example.test</Author><Comment>Oi</Comment><Viewpoint Guid="' . self::V . '"/></Comment>'
			. '<Viewpoints Guid="' . self::V . '"><Viewpoint>viewpoint.bcfv</Viewpoint><Snapshot>snapshot.png</Snapshot></Viewpoints></Markup>';
		$r = $this->read([
			'bcf.version' => '<Version VersionId="2.1"><DetailedVersion>2.1</DetailedVersion></Version>',
			self::T . '/markup.bcf' => $markup,
			self::T . '/viewpoint.bcfv' => self::bcfv(),
			self::T . '/snapshot.png' => 'png',
		]);
		self::assertSame('2.1', $r['version']);
		$t = $r['topics'][0];
		self::assertSame(['a', 'b'], $t['labels']);
		self::assertSame('Modelo.ifc', $t['files'][0]['filename']);
		self::assertSame('0J$yPqHBD12v72Y4QAuyvq', $t['files'][0]['ifc_project']);
		self::assertSame('https://example.test/x.pdf', $t['document_references'][0]['url']);
		self::assertCount(1, $t['comments']);
		self::assertSame(self::V, $t['comments'][0]['viewpoint_guid']);
		self::assertCount(1, $t['viewpoints']);
		self::assertSame(self::T . '/snapshot.png', $t['viewpoints'][0]['snapshot_entry']);
		self::assertArrayHasKey('perspective_camera', $t['viewpoints'][0]['viewpoint']);
	}

	public function testReadsBcf20FlatComponents(): void {
		$bcfv = '<VisualizationInfo><Components><Component IfcGuid="' . self::IFC . '" Selected="true" Visible="false" Color="FF00FF00"/></Components>' . self::camera() . '</VisualizationInfo>';
		$r = $this->read([
			'bcf.version' => '<Version VersionId="2.0"/>',
			self::T . '/markup.bcf' => '<Markup><Topic Guid="' . self::T . '"><Title>T</Title></Topic><Viewpoints Guid="' . self::V . '"><Viewpoint>viewpoint.bcfv</Viewpoint></Viewpoints></Markup>',
			self::T . '/viewpoint.bcfv' => $bcfv,
		]);
		$c = $r['topics'][0]['viewpoints'][0]['viewpoint']['components'];
		self::assertSame(self::IFC, $c['selection'][0]['ifc_guid']);
		self::assertSame(self::IFC, $c['visibility']['exceptions'][0]['ifc_guid']);
		self::assertSame('FF00FF00', $c['coloring'][0]['color']);
	}

	public function testBadPartsBecomeWarningsAndDoNotStopTheRest(): void {
		$r = $this->read([
			'bcf.version' => '<Version VersionId="3.0"/>',
			'ruim/markup.bcf' => '<Markup><Topic Guid="nao-e-guid"><Title>X</Title></Topic></Markup>',
			'quebrado/markup.bcf' => '<Markup><Topic',
			self::T . '/markup.bcf' => '<Markup><Topic Guid="' . self::T . '"><Title>Bom</Title><Comments><Comment Guid="x"><Comment>sem data</Comment></Comment></Comments>'
				. '<Viewpoints><ViewPoint Guid="' . self::V . '"><Viewpoint>sumiu.bcfv</Viewpoint></ViewPoint></Viewpoints></Topic></Markup>',
		]);
		self::assertCount(1, $r['topics']);
		self::assertSame('Bom', $r['topics'][0]['title']);
		self::assertNull($r['topics'][0]['comments'][0]['guid'], 'GUID inválido do comentário vira null (o serviço gera outro)');
		self::assertGreaterThanOrEqual(3, count($r['warnings']));
	}

	public function testUntitledTopicAndMissingVersionFile(): void {
		$r = $this->read([self::T . '/markup.bcf' => '<Markup><Topic Guid="' . self::T . '"/></Markup>']);
		self::assertSame('2.1', $r['version'], 'sem bcf.version assume 2.1');
		self::assertSame('(untitled)', $r['topics'][0]['title']);
	}

	public function testRejectsUnsupportedVersionAndPackagesWithoutMarkup(): void {
		try {
			$this->read(['bcf.version' => '<Version VersionId="9.9"/>', self::T . '/markup.bcf' => '<Markup/>']);
			self::fail('versão 9.9 deveria ser recusada');
		} catch (BcfImportException $e) {
			self::assertSame(BcfImportException::UNSUPPORTED, $e->kind());
		}
		try {
			$this->read(['bcf.version' => '<Version VersionId="3.0"/>', 'leiame.txt' => 'oi']);
			self::fail('sem markup.bcf deveria ser recusado');
		} catch (BcfImportException $e) {
			self::assertSame(BcfImportException::NOT_BCF, $e->kind());
		}
	}

	public function testDuplicateTopicGuidInsideTheFileKeepsTheFirst(): void {
		$m = '<Markup><Topic Guid="' . self::T . '"><Title>%s</Title></Topic></Markup>';
		$r = $this->read(['bcf.version' => '<Version VersionId="3.0"/>', 'a/markup.bcf' => sprintf($m, 'Primeiro'), 'b/markup.bcf' => sprintf($m, 'Segundo')]);
		self::assertCount(1, $r['topics']);
		self::assertSame('Primeiro', $r['topics'][0]['title']);
		self::assertNotEmpty($r['warnings']);
	}

	public function testMissingTitleIsFlaggedSoTheImporterDoesNotBlankExistingTitles(): void {
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => '<Markup><Topic Guid="' . self::T . '"/></Markup>']);
		self::assertTrue($r['topics'][0]['title_missing']);
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => '<Markup><Topic Guid="' . self::T . '"><Title>Ok</Title></Topic></Markup>']);
		self::assertFalse($r['topics'][0]['title_missing']);
	}

	public function testDoctypeIsRefusedWhateverTheEncoding(): void {
		$doc = '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x "aaaa">]><Markup><Topic Guid="' . self::T . '"><Title>&x;</Title></Topic></Markup>';
		foreach ([mb_convert_encoding($doc, 'UTF-16LE', 'UTF-8'), $doc] as $markup) {
			try {
				$this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup]);
				self::fail('DOCTYPE deveria ser recusado');
			} catch (BcfImportException $e) {
				self::assertSame(BcfImportException::UNSAFE, $e->kind());
			}
		}
	}

	public function testATopicWithAbsurdlyManyElementsIsIgnored(): void {
		$markup = '<Markup><Topic Guid="' . self::T . '"><Title>x</Title>' . str_repeat('<Labels>a</Labels>', 6000) . '</Topic></Markup>';
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup, '22222222-2222-4222-8222-222222222222/markup.bcf' => '<Markup><Topic Guid="22222222-2222-4222-8222-222222222222"><Title>b</Title></Topic></Markup>']);
		self::assertCount(1, $r['topics'], 'só o tópico normal entra');
		self::assertSame('b', $r['topics'][0]['title']);
		self::assertNotEmpty($r['warnings']);
	}

	public function testHugeComponentListKeepsTheCameraAndIsBounded(): void {
		$comp = '<Component IfcGuid="' . self::IFC . '"/>';
		$bcfv = '<VisualizationInfo><Components><Visibility DefaultVisibility="true"><Exceptions>' . str_repeat($comp, 40000) . '</Exceptions></Visibility></Components>' . self::camera() . '</VisualizationInfo>';
		$markup = '<Markup><Topic Guid="' . self::T . '"><Title>x</Title></Topic><Viewpoints Guid="' . self::V . '"><Viewpoint>vp.bcfv</Viewpoint></Viewpoints></Markup>';
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup, self::T . '/vp.bcfv' => $bcfv]);
		$vp = $r['topics'][0]['viewpoints'][0]['viewpoint'];
		self::assertArrayHasKey('perspective_camera', $vp);
		self::assertArrayNotHasKey('components', $vp, 'passou do teto de 20 000: a parte é descartada');
		self::assertNotEmpty(array_filter($r['warnings'], static fn (string $w): bool => str_contains($w, 'too many components')));
	}

	public function testDuplicateCommentAndViewpointGuidsInsideATopic(): void {
		$markup = '<Markup><Topic Guid="' . self::T . '"><Title>x</Title></Topic>'
			. '<Comment Guid="' . self::C . '"><Date>2026-03-02T09:00:00Z</Date><Author>a</Author><Comment>um</Comment></Comment>'
			. '<Comment Guid="' . self::C . '"><Date>2026-03-02T09:01:00Z</Date><Author>a</Author><Comment>dois</Comment></Comment>'
			. '<Viewpoints Guid="' . self::V . '"><Viewpoint>vp.bcfv</Viewpoint></Viewpoints>'
			. '<Viewpoints Guid="' . self::V . '"><Viewpoint>vp.bcfv</Viewpoint></Viewpoints></Markup>';
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup, self::T . '/vp.bcfv' => self::bcfv()]);
		$t = $r['topics'][0];
		self::assertSame([self::C, null], array_column($t['comments'], 'guid'), 'o segundo comentário ganha identidade nova');
		self::assertCount(1, $t['viewpoints'], 'o segundo ponto de vista com o mesmo GUID é ignorado');
		self::assertGreaterThanOrEqual(2, count($r['warnings']));
	}

	public function testDatesAreIsoOnlyAndRelativeWordsAreRejected(): void {
		$markup = '<Markup><Topic Guid="' . self::T . '"><Title>x</Title><CreationDate>next monday</CreationDate><DueDate>2026-04-01</DueDate><ModifiedDate>now</ModifiedDate></Topic></Markup>';
		$t = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup])['topics'][0];
		self::assertNull($t['modified_date']);
		self::assertSame(strtotime('2026-04-01T00:00:00Z'), $t['due_date'], 'só a data também vale');
		self::assertLessThan(5, abs(time() - $t['creation_date']), 'data inválida: usa a de agora');
	}

	public function testReferencesWithDotSlashAndBackslashesResolve(): void {
		$markup = '<Markup><Topic Guid="' . self::T . '"><Title>x</Title></Topic><Viewpoints Guid="' . self::V . '"><Viewpoint>.\vp.bcfv</Viewpoint><Snapshot>./snap.png</Snapshot></Viewpoints></Markup>';
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup, self::T . '/vp.bcfv' => self::bcfv(), self::T . '/snap.png' => "\x89PNG\r\n\x1a\n"]);
		$v = $r['topics'][0]['viewpoints'][0];
		self::assertSame(self::T . '/snap.png', $v['snapshot_entry']);
		self::assertArrayHasKey('perspective_camera', $v['viewpoint']);
	}

	public function testTheSameBcfvReferencedTwiceIsParsedOnce(): void {
		$bad = '<VisualizationInfo><Components><Selection><Component IfcGuid="curto"/></Selection></Components></VisualizationInfo>';
		$other = '44444444-4444-4444-8444-444444444444';
		$markup = '<Markup><Topic Guid="' . self::T . '"><Title>x</Title></Topic><Viewpoints Guid="' . self::V . '"><Viewpoint>vp.bcfv</Viewpoint></Viewpoints><Viewpoints Guid="' . $other . '"><Viewpoint>vp.bcfv</Viewpoint></Viewpoints></Markup>';
		$r = $this->read(['bcf.version' => '<Version VersionId="2.1"/>', self::T . '/markup.bcf' => $markup, self::T . '/vp.bcfv' => $bad]);
		self::assertCount(2, $r['topics'][0]['viewpoints']);
		self::assertCount(1, array_filter($r['warnings'], static fn (string $w): bool => str_contains($w, 'IFC GUID')), 'o aviso aparece uma vez só');
	}
}
