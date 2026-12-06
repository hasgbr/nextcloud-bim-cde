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
 * Importação `.bcfzip` pela rota do app (etapa 3.7): política por GUID, autoria, ida e volta,
 * arquivos hostis e permissões.
 */
class BcfImportApiTest extends BcfApiTestCase {
	/** @var list<string> */
	private array $tmp = [];

	protected function tearDown(): void {
		foreach ($this->tmp as $f) {
			@unlink($f);
		}
		parent::tearDown();
	}

	private function clearRateLimit(): void {
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
	}

	private function export(string $user, string $code, string $version = '3.0'): string {
		$this->clearRateLimit();
		[$client, $token] = $this->session($user);
		$r = $client->request('GET', 'index.php/apps/bimcde/bcf/export/' . $code . '?version=' . $version, ['headers' => ['requesttoken' => $token]]);
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		return $this->save((string)$r->getBody());
	}

	private function save(string $bytes): string {
		$file = (string)tempnam(sys_get_temp_dir(), 'bcfimp');
		file_put_contents($file, $bytes);
		$this->tmp[] = $file;
		return $file;
	}

	private function import(string $user, string $code, string $file, string $policy = 'skip', bool $csrf = true): Response {
		$this->clearRateLimit();
		[$client, $token] = $this->session($user);
		$multipart = [['name' => 'policy', 'contents' => $policy]];
		if ($file !== '') {
			$multipart[] = ['name' => 'file', 'contents' => fopen($file, 'r'), 'filename' => 'import.bcfzip'];
		}
		return $client->request('POST', 'index.php/apps/bimcde/bcf/import/' . $code, ['headers' => $csrf ? ['requesttoken' => $token] : [], 'multipart' => $multipart]);
	}

	/** @return array<string, mixed> */
	private function ok(Response $r): array {
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}

	/** @param array<string, string> $entries */
	private function zip(array $entries): string {
		$file = (string)tempnam(sys_get_temp_dir(), 'bcfimp');
		$this->tmp[] = $file;
		$zip = new ZipArchive();
		$zip->open($file, ZipArchive::OVERWRITE);
		foreach ($entries as $name => $data) {
			$zip->addFromString($name, $data);
		}
		$zip->close();
		return $file;
	}

	/** Apontamento completo: campos, comentário de outro usuário, ponto de vista 3D com imagem. @return array{0: array<string, mixed>, 1: array<string, mixed>} */
	private function richTopic(\OCA\BimCde\Db\Project $p): array {
		$code = $p->getCode();
		$t = $this->newTopic('arq1', $p, ['title' => 'Colisão no eixo B', 'description' => 'Viga cruza o eletroduto', 'assigned_to' => 'ele1', 'labels' => [], 'priority' => 'high']);
		$this->call('ele1', 'POST', "$code/topics/{$t['guid']}/comments", ['comment' => 'Vou verificar.']);
		$vp = $this->json($this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", [
			'perspective_camera' => ['camera_view_point' => ['x' => 1, 'y' => 2, 'z' => 3], 'camera_direction' => ['x' => 0, 'y' => 1, 'z' => 0], 'camera_up_vector' => ['x' => 0, 'y' => 0, 'z' => 1], 'field_of_view' => 60],
			'components' => ['selection' => [['ifc_guid' => self::IFC_GUID]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
		]));
		return [$t, $vp];
	}

	/** @return list<array<string, mixed>> */
	private function topics(string $user, string $code): array {
		return $this->json($this->call($user, 'GET', "$code/topics?\$orderby=creation_date asc"));
	}

	/** XML canônico sem o que muda por natureza numa importação (datas de modificação, número do servidor). */
	private function canonical(string $xml): string {
		$xml = (string)preg_replace('#<(ModifiedDate|ModifiedAuthor)>.*?</\1>#s', '', $xml);
		$xml = (string)preg_replace('/ServerAssignedId="[^"]*"/', '', $xml);
		$doc = new DOMDocument();
		$doc->loadXML($xml);
		return (string)$doc->C14N();
	}

	public function testRoundTripKeepsEverythingAndExportsEquivalentXml(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		[$t, $vp] = $this->richTopic($p);
		foreach (['3.0', '2.1'] as $version) {
			$first = $this->export('gestor1', $code, $version);
			self::assertSame(204, $this->call('gestor1', 'DELETE', "$code/topics/{$t['guid']}")->getStatusCode());
			$report = $this->ok($this->import('gestor1', $code, $first));
			self::assertSame($version, $report['version']);
			self::assertSame(1, $report['counts']['created'], json_encode($report));
			self::assertSame(1, $report['counts']['comments']);
			self::assertSame(1, $report['counts']['viewpoints']);
			self::assertSame([], $report['warnings']);

			$back = $this->json($this->call('gestor1', 'GET', "$code/topics/{$t['guid']}"));
			self::assertSame('Colisão no eixo B', $back['title']);
			self::assertSame('arq1', $back['creation_author'], 'o e-mail vira o usuário (importador gerencia a obra)');
			self::assertSame('ele1', $back['assigned_to']);
			self::assertSame('high', $back['priority']);
			$comments = $this->json($this->call('gestor1', 'GET', "$code/topics/{$t['guid']}/comments"));
			self::assertSame('ele1', $comments[0]['author']);
			$vps = $this->json($this->call('gestor1', 'GET', "$code/topics/{$t['guid']}/viewpoints"));
			self::assertSame($vp['guid'], $vps[0]['guid']);
			self::assertSame(self::IFC_GUID, $vps[0]['components']['selection'][0]['ifc_guid']);
			self::assertArrayHasKey('snapshot', $vps[0]);
			$events = $this->json($this->call('gestor1', 'GET', "$code/topics/{$t['guid']}/events"));
			self::assertContains('imported', array_column($events, 'type'));

			$second = $this->export('gestor1', $code, $version);
			$a = new ZipArchive();
			$b = new ZipArchive();
			self::assertTrue($a->open($first) && $b->open($second));
			foreach ([$t['guid'] . '/markup.bcf', $t['guid'] . '/' . $vp['guid'] . '.bcfv'] as $entry) {
				self::assertSame($this->canonical((string)$a->getFromName($entry)), $this->canonical((string)$b->getFromName($entry)), "$version $entry");
			}
			self::assertSame($a->getFromName($t['guid'] . '/' . $vp['guid'] . '.png'), $b->getFromName($t['guid'] . '/' . $vp['guid'] . '.png'));
		}
	}

	public function testPoliciesSkipOverwriteAndDuplicate(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		[$t] = $this->richTopic($p);
		$file = $this->export('arq1', $code);
		self::assertSame(200, $this->call('arq1', 'PUT', "$code/topics/{$t['guid']}", ['title' => 'Título editado'])->getStatusCode());

		$skip = $this->ok($this->import('arq1', $code, $file, 'skip'));
		self::assertSame(1, $skip['counts']['skipped']);
		self::assertSame('Título editado', $this->topics('arq1', $code)[0]['title']);

		$denied = $this->ok($this->import('ele1', $code, $file, 'overwrite'));
		self::assertSame(1, $denied['counts']['denied'], 'quem não é autor nem gerente não sobrescreve');
		self::assertSame('Título editado', $this->topics('arq1', $code)[0]['title']);

		$over = $this->ok($this->import('arq1', $code, $file, 'overwrite'));
		self::assertSame(1, $over['counts']['updated']);
		self::assertSame(0, $over['counts']['comments'], 'o comentário já existe: nada é duplicado');
		self::assertSame('Colisão no eixo B', $this->topics('arq1', $code)[0]['title']);
		self::assertCount(1, $this->json($this->call('arq1', 'GET', "$code/topics/{$t['guid']}/comments")));

		$dup = $this->ok($this->import('arq1', $code, $file, 'duplicate'));
		self::assertSame(1, $dup['counts']['duplicated']);
		$all = $this->topics('arq1', $code);
		self::assertCount(2, $all);
		self::assertNotSame($all[0]['guid'], $all[1]['guid']);
		$copy = $all[0]['guid'] === $t['guid'] ? $all[1] : $all[0];
		self::assertCount(1, $this->json($this->call('arq1', 'GET', "$code/topics/{$copy['guid']}/viewpoints")));
		self::assertCount(1, $this->json($this->call('arq1', 'GET', "$code/topics/{$t['guid']}/viewpoints")), 'o original não é tocado');
	}

	public function testGuidOfAnotherProjectIsNeverTouched(): void {
		$a = $this->setupProject();
		$b = $this->setupProject();
		[$t] = $this->richTopic($a);
		$file = $this->export('gestor1', $a->getCode());
		$report = $this->ok($this->import('gestor1', $b->getCode(), $file, 'overwrite'));
		self::assertSame(1, $report['counts']['duplicated']);
		$inB = $this->topics('gestor1', $b->getCode());
		self::assertCount(1, $inB);
		self::assertNotSame($t['guid'], $inB[0]['guid']);
		self::assertSame($t['guid'], $this->topics('gestor1', $a->getCode())[0]['guid']);
		self::assertCount(1, $this->json($this->call('gestor1', 'GET', "{$a->getCode()}/topics/{$t['guid']}/comments")), 'a obra de origem continua igual');
	}

	public function testAuthorsAreOnlyMappedToUsersWhenSafe(): void {
		$a = $this->setupProject();
		$b = $this->setupProject();
		$this->richTopic($a);
		$file = $this->export('gestor1', $a->getCode());

		// membro comum: só "seu" e-mail vira usuário; o comentário de ele1 fica como texto
		$this->ok($this->import('arq1', $b->getCode(), $file));
		$topic = $this->topics('arq1', $b->getCode())[0];
		self::assertSame('arq1', $topic['creation_author']);
		$comments = $this->json($this->call('arq1', 'GET', "{$b->getCode()}/topics/{$topic['guid']}/comments"));
		self::assertSame('bcf:ele1@example.test', $comments[0]['author'], 'ninguém passa por outra pessoa');

		// o responsável é só atribuição: mapeado por e-mail para um participante
		self::assertSame('ele1', $topic['assigned_to']);
	}

	public function testUnknownValuesAreAdjustedAndReported(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$guid = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
		$markup = '<Markup><Topic Guid="' . $guid . '" TopicType="Estranho" TopicStatus="Closed"><Title>Importado</Title><Priority>Urgentissima</Priority>'
			. '<CreationDate>2026-01-02T03:04:05Z</CreationDate><CreationAuthor>alguem@fora.example</CreationAuthor><AssignedTo>ninguem@fora.example</AssignedTo></Topic></Markup>';
		$file = $this->zip(['bcf.version' => '<Version VersionId="3.0"/>', "$guid/markup.bcf" => $markup]);
		$report = $this->ok($this->import('coord1', $code, $file));
		self::assertSame(1, $report['counts']['created']);
		self::assertNotEmpty($report['topics'][0]['notes'] ?? []);
		$t = $this->json($this->call('coord1', 'GET', "$code/topics/$guid"));
		self::assertSame('closed', $t['topic_status']);
		self::assertSame('comment', $t['topic_type'], 'tipo fora da lista cai no padrão');
		self::assertNull($t['assigned_to']);
		self::assertSame('bcf:alguem@fora.example', $t['creation_author']);
		self::assertStringStartsWith('2026-01-02T03:04:05', (string)$t['creation_date']);
	}

	public function testPdfMarkupIsRestoredWhenTheFileIsVisible(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$root = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $code);
		self::assertInstanceOf(Folder::class, $root);
		$pdf = $root->get('WIP/ARQ')->newFile('prancha.pdf', "%PDF-1.4\n%%EOF\n")->getId();
		$t = $this->newTopic('arq1', $p, ['document_references' => [['file_id' => $pdf]]]);
		$this->call('arq1', 'POST', "$code/topics/{$t['guid']}/viewpoints", [
			'kind' => 'pdf',
			'pdf_markup' => ['file_id' => $pdf, 'page' => 2, 'rect' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5], 'shapes' => [['type' => 'pin', 'points' => [['x' => 0.2, 'y' => 0.2]]]]],
			'snapshot' => ['snapshot_type' => 'png', 'snapshot_data' => self::PNG],
		]);
		$file = $this->export('arq1', $code);
		$this->call('gestor1', 'DELETE', "$code/topics/{$t['guid']}");
		$this->ok($this->import('arq1', $code, $file));
		$vps = $this->json($this->call('arq1', 'GET', "$code/topics/{$t['guid']}/viewpoints"));
		self::assertSame('pdf', $vps[0]['kind']);
		self::assertSame(2, $vps[0]['pdf_markup']['page']);
		self::assertSame($pdf, $vps[0]['pdf_markup']['file_id']);

		// quem não enxerga o arquivo (ele1 não vê o WIP da ARQ) recebe só a imagem: o file_id é de outro lugar
		$this->call('gestor1', 'DELETE', "$code/topics/{$t['guid']}");
		$report = $this->ok($this->import('ele1', $code, $file));
		self::assertSame(1, $report['counts']['created']);
		self::assertNotEmpty($report['warnings']);
		$vps = $this->json($this->call('ele1', 'GET', "$code/topics/{$t['guid']}/viewpoints"));
		self::assertSame('3d', $vps[0]['kind']);
		self::assertArrayNotHasKey('pdf_markup', $vps[0]);
		self::assertArrayHasKey('snapshot', $vps[0]);
	}

	public function testHostileFilesAreRefusedAndNothingIsSaved(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$guid = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
		$ok = '<Markup><Topic Guid="' . $guid . '"><Title>X</Title></Topic></Markup>';
		$cases = [
			'zip-slip' => $this->zip(['bcf.version' => '<Version VersionId="3.0"/>', "$guid/markup.bcf" => $ok, '../../evil.txt' => 'x']),
			'xxe' => $this->zip(['bcf.version' => '<Version VersionId="3.0"/>', "$guid/markup.bcf" => '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><Markup>&x;</Markup>']),
			'bomba' => $this->zip(['bcf.version' => '<Version VersionId="3.0"/>', "$guid/markup.bcf" => $ok, 'bomb.bin' => str_repeat("\0", 64 * 1024 * 1024)]),
			'versão' => $this->zip(['bcf.version' => '<Version VersionId="9.0"/>', "$guid/markup.bcf" => $ok]),
			'sem markup' => $this->zip(['bcf.version' => '<Version VersionId="3.0"/>', 'leiame.txt' => 'oi']),
			'texto' => $this->save('não é zip'),
		];
		foreach ($cases as $name => $file) {
			$r = $this->import('arq1', $code, $file);
			self::assertSame(400, $r->getStatusCode(), $name . ': ' . $r->getBody());
			self::assertArrayHasKey('message', $this->json($r), $name);
		}
		self::assertSame([], $this->topics('arq1', $code));
		self::assertSame(400, $this->import('arq1', $code, '')->getStatusCode(), 'sem arquivo');
		self::assertSame(400, $this->import('arq1', $code, $cases['texto'], 'apagar-tudo')->getStatusCode(), 'política inválida');
	}

	public function testPermissionsAndCsrf(): void {
		$p = $this->setupProject();
		$code = $p->getCode();
		$file = $this->zip(['bcf.version' => '<Version VersionId="3.0"/>', 'cccccccc-cccc-4ccc-8ccc-cccccccccccc/markup.bcf' => '<Markup><Topic Guid="cccccccc-cccc-4ccc-8ccc-cccccccccccc"><Title>X</Title></Topic></Markup>']);
		foreach (['leitor1', 'externo1'] as $user) {
			self::assertSame(403, $this->import($user, $code, $file)->getStatusCode(), $user);
		}
		self::assertSame(403, $this->import('arq1', 'NAOEXISTE', $file)->getStatusCode());
		self::assertSame(412, $this->import('arq1', $code, $file, 'skip', false)->getStatusCode(), 'sem o token CSRF');
		self::assertSame([], $this->topics('arq1', $code));
	}

	public function testEveryOfficialTestCaseImportsWithoutFailures(): void {
		$files = glob(__DIR__ . '/../../contract/bcf-testcases/*/*') ?: [];
		if ($files === []) {
			self::markTestSkipped('Casos de teste do BCF-XML não baixados (dev/tools/fetch-bcf-testcases.sh).');
		}
		$p = $this->setupProject();
		$code = $p->getCode();
		$expected = 0;
		foreach ($files as $file) {
			$report = $this->ok($this->import('coord1', $code, $file, 'skip'));
			self::assertSame(0, $report['counts']['failed'], basename($file) . ' ' . json_encode($report));
			self::assertSame($report['counts']['topics'], $report['counts']['created'] + $report['counts']['skipped'] + $report['counts']['duplicated'], basename($file));
			$expected += $report['counts']['created'] + $report['counts']['duplicated'];
		}
		self::assertSame($expected, count($this->json($this->call('coord1', 'GET', "$code/topics?\$top=500"))));
	}
}
