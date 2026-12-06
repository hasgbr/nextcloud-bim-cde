<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use DOMDocument;
use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;
use ZipArchive;

/**
 * Exportação `.bcfzip` pela rota do app (etapa 3.6): conteúdo, filtro, versões e permissões.
 */
class BcfExportApiTest extends BcfApiTestCase {
	protected function setUp(): void {
		parent::setUp();
		// a rota limita 10 exportações por minuto por usuário; cada teste faz várias
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
	}

	private function export(string $user, string $code, string $query = ''): Response {
		[$client, $token] = $this->session($user);
		return $client->request('GET', 'index.php/apps/bimcde/bcf/export/' . $code . $query, ['headers' => ['requesttoken' => $token]]);
	}

	private function open(Response $r): ZipArchive {
		$file = (string)tempnam(sys_get_temp_dir(), 'bcfexp');
		file_put_contents($file, (string)$r->getBody());
		$zip = new ZipArchive();
		self::assertTrue($zip->open($file), 'não é um zip');
		return $zip;
	}

	public function testExportsTopicsCommentsAndViewpointsInBothVersions(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p, ['title' => 'Colisão no eixo B', 'description' => 'Viga cruza o eletroduto', 'assigned_to' => 'ele1', 'labels' => ['estrutura']]);
		$other = $this->newTopic('ele1', $p, ['title' => 'Dúvida sobre o quadro', 'topic_type' => 'question']);
		$this->call('ele1', 'POST', "$code/topics/{$t['guid']}/comments", ['comment' => 'Vou verificar.']);
		$vp = $this->json($this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", [
			'perspective_camera' => ['camera_view_point' => ['x' => 1, 'y' => 2, 'z' => 3], 'camera_direction' => ['x' => 0, 'y' => 1, 'z' => 0], 'camera_up_vector' => ['x' => 0, 'y' => 0, 'z' => 1], 'field_of_view' => 60],
			'components' => ['selection' => [['ifc_guid' => self::IFC_GUID]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
		]));

		foreach (['3.0', '2.1'] as $version) {
			$r = $this->export('coord1', $code, "?version=$version");
			self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
			self::assertSame('application/zip', $r->getHeaderLine('Content-Type'));
			self::assertStringContainsString($code . '-issues-' . $version . '.bcfzip', $r->getHeaderLine('Content-Disposition'));
			self::assertSame('nosniff', $r->getHeaderLine('X-Content-Type-Options'));
			$zip = $this->open($r);
			self::assertStringContainsString('VersionId="' . $version . '"', (string)$zip->getFromName('bcf.version'));
			$markup = (string)$zip->getFromName($t['guid'] . '/markup.bcf');
			self::assertStringContainsString('Colisão no eixo B', $markup);
			self::assertStringContainsString('arq1@example.test', $markup, 'autor pelo e-mail da conta');
			self::assertStringContainsString('<AssignedTo>ele1@example.test</AssignedTo>', $markup);
			self::assertStringContainsString('Vou verificar.', $markup);
			self::assertNotFalse($zip->getFromName($other['guid'] . '/markup.bcf'));
			$bcfv = (string)$zip->getFromName($t['guid'] . '/' . $vp['guid'] . '.bcfv');
			self::assertStringContainsString(self::IFC_GUID, $bcfv);
			self::assertSame(base64_decode(self::PNG), $zip->getFromName($t['guid'] . '/' . $vp['guid'] . '.png'));
			self::assertSame($version === '3.0', $zip->getFromName('extensions.xml') !== false);
			$this->assertValidAgainstOfficialSchemas($zip, $version);
		}
	}

	/** Cada XML do zip contra os XSD oficiais (se baixados; o CI os baixa antes). */
	private function assertValidAgainstOfficialSchemas(ZipArchive $zip, string $version): void {
		$dir = __DIR__ . '/../../contract/bcf-xsd/' . $version . '/';
		if (!is_file($dir . 'markup.xsd')) {
			return;
		}
		// o Nextcloud desliga o carregador de entidades externas do libxml; o `xs:include` dos XSD precisa dele
		libxml_set_external_entity_loader(null);
		$validated = 0;
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$name = (string)$zip->getNameIndex($i);
			$xsd = match (true) {
				$name === 'bcf.version' => 'version.xsd',
				$name === 'project.bcfp' => 'project.xsd',
				$name === 'extensions.xml' => 'extensions.xsd',
				str_ends_with($name, '/markup.bcf') => 'markup.xsd',
				str_ends_with($name, '.bcfv') => 'visinfo.xsd',
				default => null,
			};
			if ($xsd === null) {
				continue;
			}
			$doc = new DOMDocument();
			self::assertTrue($doc->loadXML((string)$zip->getFromIndex($i)), $name);
			$previous = libxml_use_internal_errors(true);
			$ok = $doc->schemaValidate($dir . $xsd);
			$errors = implode('; ', array_map(static fn ($e): string => trim($e->message), libxml_get_errors()));
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
			self::assertTrue($ok, "$name: $errors");
			$validated++;
		}
		self::assertGreaterThanOrEqual(5, $validated);
	}

	public function testVersionDefaultsTo30AndFilterNarrowsTheExport(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$a = $this->newTopic('arq1', $p, ['title' => 'Primeiro', 'topic_type' => 'clash']);
		$b = $this->newTopic('arq1', $p, ['title' => 'Segundo', 'topic_type' => 'question']);
		$zip = $this->open($this->export('arq1', $code));
		self::assertStringContainsString('VersionId="3.0"', (string)$zip->getFromName('bcf.version'));
		self::assertNotFalse($zip->getFromName($a['guid'] . '/markup.bcf'));
		self::assertNotFalse($zip->getFromName($b['guid'] . '/markup.bcf'));

		$filtered = $this->open($this->export('arq1', $code, '?' . http_build_query(['$filter' => "topic_type eq 'question'"])));
		self::assertFalse($filtered->getFromName($a['guid'] . '/markup.bcf'));
		self::assertNotFalse($filtered->getFromName($b['guid'] . '/markup.bcf'));
		self::assertSame(400, $this->export('arq1', $code, '?' . http_build_query(['$filter' => 'nada valido']))->getStatusCode());
	}

	public function testRejectsUnknownVersionAndUnauthorizedUsers(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$this->newTopic('arq1', $p);
		self::assertSame(400, $this->export('arq1', $code, '?version=1.0')->getStatusCode());
		foreach (['leitor1', 'externo1'] as $user) {
			self::assertSame(403, $this->export($user, $code)->getStatusCode(), $user);
		}
		self::assertSame(403, $this->export('arq1', 'NAOEXISTE')->getStatusCode());
		[$client] = $this->session('arq1');
		self::assertSame(412, $client->request('GET', 'index.php/apps/bimcde/bcf/export/' . $code)->getStatusCode(), 'sem o token CSRF');
	}

	public function testPdfMarkupTravelsAsImageReferenceAndExtraFile(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $code);
		self::assertInstanceOf(Folder::class, $root);
		$pdf = $root->get('WIP/ARQ')->newFile('prancha.pdf', "%PDF-1.4\n%%EOF\n")->getId();
		$t = $this->newTopic('arq1', $p, ['document_references' => [['file_id' => $pdf]]]);
		$vp = $this->json($this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", [
			'kind' => 'pdf',
			'pdf_markup' => ['file_id' => $pdf, 'page' => 2, 'rect' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5], 'shapes' => [['type' => 'pin', 'points' => [['x' => 0.2, 'y' => 0.2]]]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
		]));
		$zip = $this->open($this->export('arq1', $code));
		self::assertFalse($zip->getFromName($t['guid'] . '/' . $vp['guid'] . '.bcfv'));
		self::assertNotFalse($zip->getFromName($t['guid'] . '/' . $vp['guid'] . '.png'));
		$extra = json_decode((string)$zip->getFromName($t['guid'] . '/bimcde-pdf-markup.json'), true);
		self::assertSame($vp['guid'], $extra['markups'][0]['viewpoint_guid']);
		self::assertSame(2, $extra['markups'][0]['pdf_markup']['page']);
		self::assertSame('prancha.pdf', $extra['markups'][0]['document']);
	}
}
