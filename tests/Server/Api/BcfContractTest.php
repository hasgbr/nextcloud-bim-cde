<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use JsonSchema\Constraints\Constraint;
use JsonSchema\SchemaStorage;
use JsonSchema\Validator;

/**
 * Contrato: as respostas da API interna de apontamentos validam nos JSON Schemas oficiais da
 * BCF-API 3.0 (draft-03), baixados por `dev/tools/fetch-bcf-schemas.sh` (não ficam no repositório).
 * Sem os schemas o teste é pulado localmente; no CI o passo de download roda antes.
 */
class BcfContractTest extends BcfApiTestCase {
	private const DIR = __DIR__ . '/../../contract/schemas/';

	protected function setUp(): void {
		parent::setUp();
		if (!is_file(self::DIR . 'Collaboration/Topic/topic_GET.json')) {
			if (getenv('CI')) {
				self::fail('Schemas da BCF-API ausentes: rode dev/tools/fetch-bcf-schemas.sh');
			}
			self::markTestSkipped('Rode dev/tools/fetch-bcf-schemas.sh para baixar os schemas da BCF-API 3.0.');
		}
	}

	/** @param mixed $data resposta decodificada como objeto (stdClass) */
	private function assertValid(mixed $data, string $schemaFile): void {
		$storage = new SchemaStorage();
		$uri = 'file://' . realpath(self::DIR . $schemaFile);
		$schema = json_decode((string)file_get_contents(self::DIR . $schemaFile));
		// os schemas oficiais são draft-03 mesmo quando não o declaram; as referências relativas
		// ("../Action/x.json") são resolvidas pelo SchemaStorage a partir do URI do arquivo
		$schema->{'$schema'} ??= 'http://json-schema.org/draft-03/schema#';
		$storage->addSchema($uri, $schema);
		$validator = new Validator(new \JsonSchema\Constraints\Factory($storage));
		$validator->validate($data, $storage->getSchema($uri), Constraint::CHECK_MODE_NORMAL);
		self::assertTrue($validator->isValid(), $schemaFile . ': ' . json_encode($validator->getErrors(), JSON_UNESCAPED_UNICODE) . ' em ' . json_encode($data, JSON_UNESCAPED_UNICODE));
	}

	private function obj(\Psr\Http\Message\ResponseInterface $r): mixed {
		self::assertLessThan(300, $r->getStatusCode(), (string)$r->getBody());
		return json_decode((string)$r->getBody());
	}

	public function testResponsesMatchTheOfficialSchemas(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p, ['description' => 'x', 'labels' => ['a'], 'priority' => 'high', 'assigned_to' => 'ele1', 'due_date' => '2026-12-31T00:00:00Z', 'stage' => null]);
		$g = $t['guid'];
		$base = "$code/topics/$g";
		$this->assertValid($this->obj($this->call('arq1', 'GET', $base . '?includeAuthorization=true')), 'Collaboration/Topic/topic_GET.json');
		foreach ($this->obj($this->call('coord1', 'GET', "$code/topics?includeAuthorization=true")) as $topic) {
			$this->assertValid($topic, 'Collaboration/Topic/topic_GET.json');
		}
		$this->assertValid($this->obj($this->call('arq1', 'PUT', $base, ['topic_status' => 'closed', 'title' => 'novo'])), 'Collaboration/Topic/topic_GET.json');

		$vpBody = [
			'perspective_camera' => ['camera_view_point' => ['x' => 1, 'y' => 2, 'z' => 3], 'camera_direction' => ['x' => 0, 'y' => 1, 'z' => 0], 'camera_up_vector' => ['x' => 0, 'y' => 0, 'z' => 1], 'field_of_view' => 60],
			'components' => ['selection' => [['ifc_guid' => self::IFC_GUID]], 'visibility' => ['default_visibility' => true, 'exceptions' => [['ifc_guid' => self::IFC_GUID]]]],
			'clipping_planes' => [['location' => ['x' => 0, 'y' => 0, 'z' => 1], 'direction' => ['x' => 0, 'y' => 0, 'z' => 1]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
		];
		$vp = $this->obj($this->call('arq1', 'POST', $base . '/viewpoints', $vpBody));
		$this->assertValid($vp, 'Collaboration/Viewpoint/viewpoint_GET.json');
		$this->assertValid($this->obj($this->call('arq1', 'GET', $base . '/viewpoints/' . $vp->guid)), 'Collaboration/Viewpoint/viewpoint_GET.json');
		foreach ($this->obj($this->call('arq1', 'GET', $base . '/viewpoints')) as $v) {
			$this->assertValid($v, 'Collaboration/Viewpoint/viewpoint_GET.json');
		}

		$c = $this->obj($this->call('ele1', 'POST', $base . '/comments', ['comment' => 'olá', 'viewpoint_guid' => $vp->guid]));
		$this->assertValid($c, 'Collaboration/Comment/comment_GET.json');
		foreach ($this->obj($this->call('ele1', 'GET', $base . '/comments?includeAuthorization=true')) as $x) {
			$this->assertValid($x, 'Collaboration/Comment/comment_GET.json');
		}
		$this->assertValid($this->obj($this->call('ele1', 'PUT', $base . '/comments/' . $c->guid, ['comment' => 'editado'])), 'Collaboration/Comment/comment_GET.json');

		foreach ($this->obj($this->call('arq1', 'GET', $base . '/events')) as $e) {
			$this->assertValid($e, 'Collaboration/Events/topic_event_GET.json');
		}
		$other = $this->newTopic('arq1', $p, ['title' => 'B']);
		foreach ($this->obj($this->call('arq1', 'PUT', $base . '/related_topics', [['related_topic_guid' => $other['guid']]])) as $rt) {
			$this->assertValid($rt, 'Collaboration/RelatedTopic/related_topic_GET.json');
		}
		foreach ($this->obj($this->call('arq1', 'GET', $base))->related_topics as $rt) {
			$this->assertValid($rt, 'Collaboration/RelatedTopic/related_topic_GET.json');
		}
		foreach ($this->obj($this->call('arq1', 'PUT', $base . '/document_references', ['document_references' => [['url' => 'https://example.test/a.pdf', 'description' => 'd']]])) as $ref) {
			$this->assertValid($ref, 'Collaboration/DocumentReference/document_reference_GET.json');
		}
	}

	public function testErrorsKeepTheStandardShape(): void {
		$p = $this->setupProject();
		$r = $this->call('arq1', 'POST', $p->getCode() . '/topics', ['topic_type' => 'clash']);
		self::assertSame(400, $r->getStatusCode());
		$err = json_decode((string)$r->getBody());
		self::assertIsString($err->message ?? null);
	}
}
