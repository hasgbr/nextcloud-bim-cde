<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\AuditEntryMapper;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 5.2: convenção de nomenclatura e tabela de classificação pela rota do app, com permissões e
 * mensagens no idioma de quem lê (gestor1 e arq1 em idiomas diferentes no seed).
 */
class NamingApiTest extends BcfApiTestCase {
	protected function setUp(): void {
		parent::setUp();
		// a importação limita 10 por hora por usuário
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
	}

	protected function tearDown(): void {
		$q = Server::get(IDBConnection::class)->getQueryBuilder();
		$q->delete('bimcde_classifications')->executeStatement();
		parent::tearDown();
	}

	private function api(string $user, string $method, string $path, ?array $body = null, bool $csrf = true): Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => $csrf ? ['requesttoken' => $token] : []];
		if ($body !== null) {
			$options['json'] = $body;
		}
		return $client->request($method, 'index.php/apps/bimcde/api/v1/projects/' . $path, $options);
	}

	public function testTheDefaultConventionAcceptsTheProjectsOwnNames(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		$show = $this->json($this->api('arq1', 'GET', "$id/naming"));
		self::assertFalse($show['custom']);
		self::assertSame('-', $show['convention']['delimiter']);
		self::assertCount(7, $show['convention']['fields']);
		self::assertSame([$p->getCode()], $show['convention']['fields'][0]['codes']);
		$ok = $this->json($this->api('arq1', 'POST', "$id/naming/validate", ['filename' => $p->getCode() . '-ARQ-ZZ-ZZ-M3-A-0001.ifc']));
		self::assertTrue($ok['valid'], json_encode($ok));
		self::assertSame([], $ok['errors']);
	}

	public function testErrorsComeInTheReadersLanguage(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		$name = $p->getCode() . '-ARQ-ZZ-ZZ-ZZ-A-1.ifc';
		// arq1 está em inglês, gestor1 em pt_BR (seed)
		$en = $this->json($this->api('arq1', 'POST', "$id/naming/validate", ['filename' => $name]));
		$pt = $this->json($this->api('gestor1', 'POST', "$id/naming/validate", ['filename' => $name]));
		self::assertFalse($en['valid']);
		self::assertSame(['type', 'number'], array_column($en['errors'], 'field'));
		self::assertStringContainsString('Field "Type"', $en['errors'][0]['message']);
		self::assertStringContainsString('is not an accepted code', $en['errors'][0]['message']);
		self::assertStringContainsString('Campo "Tipo"', $pt['errors'][0]['message']);
	}

	public function testOnlyTheProjectAdminSavesAndTheRulesTakeEffect(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		$cfg = ['delimiter' => '_', 'fields' => [
			['key' => 'project', 'label_pt' => 'Obra', 'label_en' => 'Project', 'codes' => [$p->getCode()]],
			['key' => 'seq', 'label_pt' => 'Sequência', 'label_en' => 'Sequence', 'charset' => 'digits', 'min' => 3, 'max' => 3],
		]];
		foreach (['arq1', 'coord1', 'leitor1'] as $user) {
			self::assertSame(403, $this->api($user, 'PUT', "$id/naming", $cfg)->getStatusCode(), $user);
		}
		self::assertNotSame(200, $this->api('gestor1', 'PUT', "$id/naming", $cfg, false)->getStatusCode(), 'sem token CSRF não grava');
		$r = $this->api('gestor1', 'PUT', "$id/naming", $cfg);
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		self::assertTrue($this->json($this->api('arq1', 'GET', "$id/naming"))['custom']);
		self::assertTrue($this->json($this->api('arq1', 'POST', "$id/naming/validate", ['filename' => $p->getCode() . '_042.pdf']))['valid']);
		self::assertFalse($this->json($this->api('arq1', 'POST', "$id/naming/validate", ['filename' => $p->getCode() . '-042.pdf']))['valid']);
		// a mudança fica na auditoria
		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($id, 20));
		self::assertContains('naming.changed', $actions);
	}

	public function testInvalidConfigurationsAreRefusedWithATranslatedMessage(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		$bad = [
			'delimiter muda' => ['delimiter' => '.', 'fields' => [['key' => 'a', 'label_en' => 'A']]],
			'sem campos' => ['delimiter' => '-', 'fields' => []],
			'regex não existe' => ['delimiter' => '-', 'fields' => [['key' => 'a', 'label_en' => 'A', 'charset' => '.*']]],
			'código com delimitador' => ['delimiter' => '-', 'fields' => [['key' => 'a', 'label_en' => 'A', 'codes' => ['A-B']]]],
		];
		foreach ($bad as $label => $cfg) {
			$r = $this->api('gestor1', 'PUT', "$id/naming", $cfg);
			self::assertSame(400, $r->getStatusCode(), $label . ': ' . $r->getBody());
			self::assertNotSame('', $this->json($r)['message'] ?? '');
		}
		self::assertFalse($this->json($this->api('arq1', 'GET', "$id/naming"))['custom'], 'nada foi gravado');
	}

	public function testNonMembersAndAnonymousGetNothing(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		foreach (['externo1'] as $user) {
			self::assertSame(403, $this->api($user, 'GET', "$id/naming")->getStatusCode());
			self::assertSame(403, $this->api($user, 'POST', "$id/naming/validate", ['filename' => 'x'])->getStatusCode());
			self::assertSame(403, $this->api($user, 'GET', "$id/classifications")->getStatusCode());
			self::assertSame(403, $this->api($user, 'PUT', "$id/classifications", ['csv' => "A;b\n"])->getStatusCode());
		}
		self::assertSame(403, $this->api('arq1', 'GET', '999999/naming')->getStatusCode(), 'obra inexistente = mesma resposta');
		self::assertNotSame(200, $this->api('arq1', 'POST', "$id/naming/validate", ['filename' => 'x'], false)->getStatusCode(), 'sem token CSRF');
	}

	public function testClassificationImportReplacesTheTableAllOrNothing(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		$csv = "\xEF\xBB\xBFcodigo;descricao\r\n21.01;Fundações rasas\r\n21.02;\"Fundações profundas; estacas\"\r\n\r\n23.10;Estruturas de concreto\r\n";
		$r = $this->api('gestor1', 'PUT', "$id/classifications", ['csv' => $csv]);
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		self::assertSame(3, $this->json($r)['imported']);
		$all = $this->json($this->api('arq1', 'GET', "$id/classifications"));
		self::assertSame(3, $all['total']);
		self::assertSame(['21.01', '21.02', '23.10'], array_column($all['items'], 'code'));
		self::assertSame('Fundações profundas; estacas', $all['items'][1]['description']);
		// busca por código e por descrição, sem diferenciar caixa
		self::assertSame(['23.10'], array_column($this->json($this->api('arq1', 'GET', "$id/classifications?q=CONCRETO"))['items'], 'code'));
		self::assertSame(['21.01', '21.02'], array_column($this->json($this->api('arq1', 'GET', "$id/classifications?q=21."))['items'], 'code'));
		self::assertSame([], $this->json($this->api('arq1', 'GET', "$id/classifications?q=%25"))['items'], 'o curinga LIKE é literal');

		// um arquivo com defeito não muda nada e diz a linha
		$bad = $this->api('gestor1', 'PUT', "$id/classifications", ['csv' => "10.1;Ok\n10.1;Repetido\n;Sem código\n"]);
		self::assertSame(400, $bad->getStatusCode());
		self::assertStringContainsString('Linha 2', $this->json($bad)['message']);
		self::assertSame(3, $this->json($this->api('arq1', 'GET', "$id/classifications"))['total'], 'a tabela anterior continua');

		// só o administrador importa
		foreach (['arq1', 'coord1', 'leitor1'] as $user) {
			self::assertSame(403, $this->api($user, 'PUT', "$id/classifications", ['csv' => $csv])->getStatusCode(), $user);
		}
		// substituir de verdade
		self::assertSame(1, $this->json($this->api('gestor1', 'PUT', "$id/classifications", ['csv' => "X1,Único\n"]))['imported']);
		self::assertSame(1, $this->json($this->api('arq1', 'GET', "$id/classifications"))['total']);
	}

	public function testClassificationRefusesWhatIsNotATable(): void {
		$p = $this->setupProject();
		$id = $p->getId();
		self::assertSame(400, $this->api('gestor1', 'PUT', "$id/classifications", ['csv' => ''])->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'PUT', "$id/classifications", ['csv' => str_repeat('A', 65) . ";desc\n"])->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'PUT', "$id/classifications", ['csv' => 'A;' . str_repeat('d', 256) . "\n"])->getStatusCode());
		self::assertSame(413, $this->api('gestor1', 'PUT', "$id/classifications", ['csv' => str_repeat("A;b\n", 600000)])->getStatusCode());
	}
}
