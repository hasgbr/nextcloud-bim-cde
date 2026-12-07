<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Spreadsheet\Csv;
use OCA\BimCde\Spreadsheet\Xlsx;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 5.9: troca de metadados (PR 1015 §7): exportação do registro de documentos por visibilidade e idioma
 * dos documentos da obra, e importação de título, descrição, adequação e classificação com simulação, tudo ou
 * nada, só para o administrador e só em obra ativa.
 */
class MetadataApiTest extends BcfApiTestCase {
	private Project $p;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
		$this->p = $this->setupProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $teams->findByProjectAndCode($this->p->getId(), 'ARQ')->getId(), 'test');
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'ele_lider', Role::TeamLead, $teams->findByProjectAndCode($this->p->getId(), 'ELE')->getId(), 'test');
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Appointing, null, 'test');
	}

	private function api(string $user, string $method, string $path, ?array $body = null): Response {
		[$client, $token] = $this->session($user);
		$options = ['headers' => ['requesttoken' => $token]];
		if ($body !== null) {
			$options['json'] = $body;
		}
		return $client->request($method, 'index.php/apps/bimcde/api/v1/projects/' . $this->p->getId() . '/' . $path, $options);
	}

	/** @return array<string, mixed> */
	private function ok(Response $r, int $status = 200): array {
		self::assertSame($status, $r->getStatusCode(), (string)$r->getBody());
		return $this->json($r);
	}

	private function cname(string $team, string $n): string {
		return $this->p->getCode() . "-$team-ZZ-ZZ-M3-A-$n";
	}

	private function root(): Folder {
		$node = Server::get(ServiceAccount::class)->folder()->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $node);
		return $node;
	}

	private function container(string $team, string $n): Container {
		return Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $this->cname($team, $n));
	}

	/** Leva um arquivo do WIP até Compartilhado. */
	private function shared(string $team, string $n, string $content, string $title = 'Planta'): Container {
		$dir = $this->root()->get('WIP/' . $team);
		self::assertInstanceOf(Folder::class, $dir);
		$name = $this->cname($team, $n);
		$file = $dir->newFile("$name.ifc", $content);
		self::assertInstanceOf(File::class, $file);
		[$member, $lead] = $team === 'ARQ' ? ['arq1', 'arq_lider'] : ['ele1', 'ele_lider'];
		$review = $this->ok($this->api($member, 'POST', 'reviews', ['fileId' => $file->getId(), 'suitability_code' => 'coordination', 'title' => $title, 'description' => 'Descrição original']), 201);
		$this->ok($this->api($lead, 'POST', 'reviews/' . $review['id'] . '/approve'));
		return $this->container($team, $n);
	}

	/** Leva o contêiner de Compartilhado a Publicado por um pacote. */
	private function publish(Container $c): void {
		$pkg = $this->ok($this->api('coord1', 'POST', 'packages', ['title' => 'Entrega', 'containerIds' => [$c->getId()]]), 201);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/authorize'));
		$this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept'));
	}

	/** @return list<list<string>> */
	private function export(string $user, string $query = 'format=csv'): array {
		$r = $this->api($user, 'GET', 'metadata/export?' . $query);
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		return Csv::read((string)$r->getBody());
	}

	/** @param list<list<string>> $table */
	private function import(string $user, array $table, bool $dryRun = true): Response {
		return $this->api($user, 'POST', 'metadata/import', ['format' => 'csv', 'content' => Csv::write($table), 'dryRun' => $dryRun]);
	}

	/** @param list<array<string, mixed>> $rows */
	private function row(array $rows, string $id): array {
		foreach ($rows as $r) {
			if ($r['containerId'] === $id) {
				return $r;
			}
		}
		self::fail("sem a linha de $id");
	}

	public function testExportFollowsVisibilityLanguageAndNeutralisesFormulas(): void {
		$this->shared('ARQ', '0001', 'planta arq', '=HYPERLINK("x")');
		$this->shared('ELE', '0002', 'planta ele');
		$c = $this->shared('ARQ', '0003', 'planta publicada');
		$this->publish($c);

		self::assertSame(403, $this->api('externo1', 'GET', 'metadata/export?format=csv')->getStatusCode());
		$admin = $this->export('gestor1');
		self::assertCount(4, $admin, 'cabeçalho + 3 contêineres');
		$h = array_flip($admin[0]);
		self::assertSame(['ID do contêiner', 'Título', 'Descrição', 'Equipe', 'Estado', 'Revisão', 'Código de adequação', 'Adequação', 'Classificação', 'Criado em', 'Atualizado em', 'Tamanho (bytes)', 'SHA-256', 'Caminho'], $admin[0], 'cabeçalhos no idioma dos documentos da obra (pt_BR)');
		$byId = [];
		foreach (array_slice($admin, 1) as $r) {
			$byId[$r[0]] = $r;
		}
		$ra = $byId[$this->cname('ARQ', '0001')];
		self::assertSame('Compartilhado', $ra[$h['Estado']]);
		self::assertSame('C01', $ra[$h['Revisão']]);
		self::assertSame('coordination', $ra[$h['Código de adequação']]);
		self::assertSame('ARQ', $ra[$h['Equipe']]);
		self::assertSame(hash('sha256', 'planta arq'), $ra[$h['SHA-256']]);
		self::assertSame((string)strlen('planta arq'), $ra[$h['Tamanho (bytes)']]);
		self::assertStringContainsString('01_COMPARTILHADO', $ra[$h['Caminho']]);
		self::assertSame('=HYPERLINK("x")', $ra[$h['Título']], 'a leitura devolve o texto original');
		self::assertSame('P01', $byId[$this->cname('ARQ', '0003')][$h['Revisão']]);
		self::assertSame('Publicado', $byId[$this->cname('ARQ', '0003')][$h['Estado']]);

		$raw = (string)$this->api('gestor1', 'GET', 'metadata/export?format=csv')->getBody();
		self::assertStringContainsString("'=HYPERLINK", $raw, 'no arquivo a fórmula vem neutralizada');
		$csv = $this->api('gestor1', 'GET', 'metadata/export?format=csv');
		self::assertStringContainsString('attachment', $csv->getHeaderLine('Content-Disposition'));
		self::assertSame('nosniff', $csv->getHeaderLine('X-Content-Type-Options'));

		// visibilidade: o leitor vê só o publicado; os demais membros veem C/P de todas as equipes
		self::assertCount(2, $this->export('leitor1'), 'leitor: cabeçalho + o publicado');
		self::assertCount(4, $this->export('arq1'));
		self::assertCount(4, $this->export('contratante1'));
		self::assertSame(400, $this->api('gestor1', 'GET', 'metadata/export?format=pdf')->getStatusCode());

		// XLSX leva o mesmo conteúdo
		$x = $this->api('gestor1', 'GET', 'metadata/export?format=xlsx');
		self::assertSame(200, $x->getStatusCode());
		$trim = static fn (array $t): array => array_map(static function (array $r): array {
			while ($r !== [] && end($r) === '') {
				array_pop($r);
			}
			return $r;
		}, $t);
		self::assertSame($trim($admin), Xlsx::read((string)$x->getBody()));

		$actions = array_map(static fn ($e) => $e->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 50, 0));
		self::assertContains('metadata.exported', $actions);
	}

	public function testTheDocumentLanguageOfTheProjectDecidesTheCodes(): void {
		$this->shared('ARQ', '0001', 'x');
		$p = Server::get(\OCA\BimCde\Db\ProjectMapper::class)->find($this->p->getId());
		$p->setSettings(['document_language' => 'en'] + (is_array($p->getSettings()) ? $p->getSettings() : []));
		Server::get(\OCA\BimCde\Db\ProjectMapper::class)->update($p);
		$rows = $this->export('gestor1');
		self::assertSame('Container ID', $rows[0][0]);
		self::assertSame('Shared', $rows[1][array_search('State', $rows[0], true)]);
		self::assertSame('S01', $rows[1][array_search('Revision', $rows[0], true)], 'em inglês a letra do estado compartilhado é S');
		// o administrador importa com os cabeçalhos em qualquer dos idiomas
		$r = $this->ok($this->import('gestor1', [['Container ID', 'Título'], [$this->cname('ARQ', '0001'), 'Novo']]));
		self::assertSame(1, $r['changed']);
	}

	public function testOnlyTheAdminImportsAndDryRunChangesNothing(): void {
		$a = $this->shared('ARQ', '0001', 'a', 'Título A');
		$id = $this->cname('ARQ', '0001');
		$table = [['container_id', 'title', 'description', 'suitability', 'classification'], [$id, 'Título novo', 'Descrição nova', 'information', 'Ac_15']];
		foreach (['externo1', 'leitor1', 'arq1', 'arq_lider', 'coord1', 'contratante1'] as $u) {
			self::assertSame(403, $this->import($u, $table)->getStatusCode(), $u);
		}
		$sim = $this->ok($this->import('gestor1', $table));
		self::assertTrue($sim['dryRun']);
		self::assertFalse($sim['applied']);
		self::assertSame(1, $sim['changed']);
		self::assertSame(0, $sim['errors']);
		$row = $this->row($sim['rows'], $id);
		self::assertSame('update', $row['action']);
		self::assertSame(2, $row['line']);
		$fields = array_column($row['changes'], null, 'field');
		self::assertSame(['from' => 'Título A', 'to' => 'Título novo'], ['from' => $fields['title']['from'], 'to' => $fields['title']['to']]);
		self::assertSame('coordination', $fields['suitability']['from']);
		self::assertSame('information', $fields['suitability']['to']);
		self::assertSame('', $fields['classification']['from']);
		$after = $this->container('ARQ', '0001');
		self::assertSame('Título A', $after->getTitle(), 'a simulação não grava');
		self::assertSame($a->getUpdatedAt(), $after->getUpdatedAt());

		// padrão do servidor: sem dryRun explícito, simula
		$def = $this->ok($this->api('gestor1', 'POST', 'metadata/import', ['format' => 'csv', 'content' => Csv::write($table)]));
		self::assertTrue($def['dryRun']);
		self::assertSame('Título A', $this->container('ARQ', '0001')->getTitle());

		$done = $this->ok($this->import('gestor1', $table, false));
		self::assertTrue($done['applied']);
		self::assertFalse($done['dryRun']);
		$c = $this->container('ARQ', '0001');
		self::assertSame('Título novo', $c->getTitle());
		self::assertSame('Descrição nova', $c->getDescription());
		self::assertSame('information', $c->getSuitabilityCode());
		self::assertSame('Ac_15', $c->getClassificationCode());
		self::assertSame('gestor1', $c->getUpdatedBy());
		self::assertSame('shared', $c->getState(), 'o estado nunca muda por aqui');
		self::assertSame(1, $c->getSharedRev());

		// repetir o mesmo arquivo não muda nada
		$again = $this->ok($this->import('gestor1', $table, false));
		self::assertSame(0, $again['changed']);
		self::assertSame(1, $again['unchanged']);

		$audit = array_values(array_filter(Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 50, 0), static fn ($e) => $e->getAction() === 'metadata.imported'));
		self::assertCount(1, $audit, 'só a importação que mudou algo é auditada');
		$data = $audit[0]->getData();
		self::assertSame(1, $data['containers']);
		self::assertSame([$id], $data['ids']);
		self::assertEqualsCanonicalizing(['title', 'description', 'suitability', 'classification'], $data['fields']);
	}

	public function testMissingColumnsAreLeftAloneAndEmptyCellsClear(): void {
		$this->shared('ARQ', '0001', 'a', 'Título A');
		$id = $this->cname('ARQ', '0001');
		$this->ok($this->import('gestor1', [['container_id', 'classification'], [$id, 'Ac_15']], false));
		$c = $this->container('ARQ', '0001');
		self::assertSame('Título A', $c->getTitle(), 'coluna ausente: não toca');
		self::assertSame('Descrição original', $c->getDescription());
		self::assertSame('Ac_15', $c->getClassificationCode());
		// célula vazia limpa o campo
		$r = $this->ok($this->import('gestor1', [['container_id', 'description', 'classification'], [$id, '', '']], false));
		self::assertSame(1, $r['changed']);
		$c = $this->container('ARQ', '0001');
		self::assertNull($c->getDescription());
		self::assertNull($c->getClassificationCode());
		self::assertSame('Título A', $c->getTitle());
		// as colunas só de exportação (estado, revisão, caminho…) são ignoradas
		$r = $this->ok($this->import('gestor1', [['container_id', 'title', 'state', 'revision', 'sha256', 'path'], [$id, 'Título A', 'Publicado', 'P09', 'abc', 'x/y']], false));
		self::assertSame(0, $r['changed']);
		$c = $this->container('ARQ', '0001');
		self::assertSame('shared', $c->getState());
		self::assertSame(1, $c->getSharedRev());
	}

	public function testASingleErrorStopsTheWholeImport(): void {
		$this->shared('ARQ', '0001', 'a', 'Título A');
		$this->shared('ELE', '0002', 'b', 'Título B');
		$a = $this->cname('ARQ', '0001');
		$b = $this->cname('ELE', '0002');
		$head = ['container_id', 'title', 'suitability'];
		$bad = [
			$head,
			[$a, 'Mudou', ''],
			['NAO-EXISTE-0001', 'x', ''],
			[$b, 'Outro', 'as_built'],
			[$a, 'de novo', ''],
			[$b, str_repeat('x', 256), ''],
		];
		$sim = $this->ok($this->import('gestor1', $bad));
		self::assertSame(1, $sim['changed']);
		self::assertSame(4, $sim['errors']);
		self::assertSame('error', $this->row($sim['rows'], 'NAO-EXISTE-0001')['action']);
		self::assertStringContainsString('NAO-EXISTE-0001', implode(' ', $this->row($sim['rows'], 'NAO-EXISTE-0001')['messages']));
		$errs = array_values(array_filter($sim['rows'], static fn ($r) => $r['action'] === 'error'));
		self::assertSame([3, 4, 5, 6], array_column($errs, 'line'));
		$applied = $this->ok($this->import('gestor1', $bad, false));
		self::assertFalse($applied['applied']);
		self::assertSame('Título A', $this->container('ARQ', '0001')->getTitle(), 'tudo ou nada: nem a linha boa foi gravada');
		self::assertSame('coordination', $this->container('ELE', '0002')->getSuitabilityCode());

		// um código de adequação de Publicado não vale para um contêiner Compartilhado; um que não existe também não
		$r = $this->ok($this->import('gestor1', [$head, [$a, 'x', 'as_built']]));
		self::assertSame(1, $r['errors']);
		$r = $this->ok($this->import('gestor1', [$head, [$a, 'x', 'inventado']]));
		self::assertSame(1, $r['errors']);
		// corrigido, aplica
		$r = $this->ok($this->import('gestor1', [$head, [$a, 'Mudou', 'review'], [$b, 'Outro', 'information']], false));
		self::assertTrue($r['applied']);
		self::assertSame(2, $r['changed']);
		self::assertSame('review', $this->container('ARQ', '0001')->getSuitabilityCode());
		self::assertSame('Outro', $this->container('ELE', '0002')->getTitle());
	}

	public function testClassificationMustBeInTheTableWhenTheProjectHasOne(): void {
		$this->shared('ARQ', '0001', 'a');
		$id = $this->cname('ARQ', '0001');
		self::assertSame(0, $this->ok($this->import('gestor1', [['container_id', 'classification'], [$id, 'Qualquer-Coisa']]))['errors'], 'sem tabela, texto livre');
		$this->ok($this->api('gestor1', 'PUT', 'classifications', ['csv' => "code;descricao\nAc_15;Pavimento\nAc_20;Cobertura\n"]));
		$r = $this->ok($this->import('gestor1', [['container_id', 'classification'], [$id, 'Qualquer-Coisa']]));
		self::assertSame(1, $r['errors']);
		self::assertSame(0, $this->ok($this->import('gestor1', [['container_id', 'classification'], [$id, 'Ac_20']], false))['errors']);
		self::assertSame('Ac_20', $this->container('ARQ', '0001')->getClassificationCode());
	}

	public function testXlsxImportAndFileValidation(): void {
		$this->shared('ARQ', '0001', 'a', 'Título A');
		$id = $this->cname('ARQ', '0001');
		$xlsx = Xlsx::write([['container_id', 'title'], [$id, 'Pela planilha']], 'Registro');
		$r = $this->ok($this->api('gestor1', 'POST', 'metadata/import', ['format' => 'xlsx', 'content' => base64_encode($xlsx), 'dryRun' => false]));
		self::assertTrue($r['applied']);
		self::assertSame('Pela planilha', $this->container('ARQ', '0001')->getTitle());

		$bad = static fn (string $content, string $format = 'csv'): array => ['format' => $format, 'content' => $content, 'dryRun' => true];
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad('***não é base64***', 'xlsx'))->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad(base64_encode('isto não é um zip'), 'xlsx'))->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad('', 'csv'))->getStatusCode(), 'arquivo vazio');
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad("container_id\n$id\n"))->getStatusCode(), 'sem coluna editável');
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad("title\nX\n"))->getStatusCode(), 'sem a coluna do ID');
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad('container_id,title', 'csv'))->getStatusCode(), 'só o cabeçalho');
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad("container_id,title\n$id,x\n", 'pdf'))->getStatusCode());
		self::assertSame(413, $this->api('gestor1', 'POST', 'metadata/import', $bad(str_repeat('a', 6 * 1024 * 1024 + 1)))->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'POST', 'metadata/import', $bad("container_id,title\n" . str_repeat("$id,x\n", 5001)))->getStatusCode(), 'linhas demais');
		// um XLSX com macro/entidade externa não passa (a leitura rejeita DOCTYPE/ENTITY)
		self::assertSame('Pela planilha', $this->container('ARQ', '0001')->getTitle());
	}

	public function testAClosedProjectDoesNotAcceptImportsButStillExports(): void {
		$this->shared('ARQ', '0001', 'a', 'Título A');
		$id = $this->cname('ARQ', '0001');
		$this->ok($this->api('gestor1', 'POST', 'close', ['reason' => 'obra entregue']));
		self::assertSame(409, $this->import('gestor1', [['container_id', 'title'], [$id, 'x']], false)->getStatusCode());
		self::assertSame('Título A', $this->container('ARQ', '0001')->getTitle());
		self::assertCount(2, $this->export('gestor1'), 'o registro continua exportável');
	}
}
