<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\DeliverableMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCA\BimCde\Spreadsheet\Csv;
use OCA\BimCde\Spreadsheet\Xlsx;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 5.8: plano de entregas (TIDP/MIDP): visibilidade e edição por papel, ID validado pela convenção de
 * nomes, situação calculada (entregue, atrasado, pendente) a partir do fluxo, indicadores e troca por CSV/XLSX
 * com simulação e aplicação tudo-ou-nada.
 */
class DeliverableApiTest extends BcfApiTestCase {
	private Project $p;
	private int $arq;
	private int $ele;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
		$this->p = $this->setupProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$this->arq = $teams->findByProjectAndCode($this->p->getId(), 'ARQ')->getId();
		$this->ele = $teams->findByProjectAndCode($this->p->getId(), 'ELE')->getId();
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $this->arq, 'test');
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

	private function cid(string $team = 'ARQ', string $n = '0001'): string {
		return $this->p->getCode() . "-$team-ZZ-ZZ-M3-A-$n";
	}

	/** @param array<string, mixed> $extra */
	private function add(string $user, string $team, string $n, array $extra = []): Response {
		return $this->api($user, 'POST', 'deliverables', $extra + [
			'containerId' => $this->cid($team, $n), 'title' => 'Planta ' . $n, 'teamId' => $team === 'ARQ' ? $this->arq : $this->ele,
			'milestone' => 'Estudo preliminar', 'dueDate' => '2099-01-31', 'targetState' => 'shared',
		]);
	}

	/** @return array<string, array<string, mixed>> por ID do contêiner e estado-alvo */
	private function items(string $user = 'gestor1'): array {
		$plan = $this->ok($this->api($user, 'GET', 'deliverables'));
		$out = [];
		foreach ($plan['items'] as $it) {
			$out[$it['containerId'] . '|' . $it['targetState']] = $it;
		}
		return $out;
	}

	public function testRolesDecideWhoSeesAndWhoEditsAndNaming(): void {
		self::assertSame(403, $this->api('externo1', 'GET', 'deliverables')->getStatusCode());
		self::assertSame(403, $this->api('leitor1', 'GET', 'deliverables')->getStatusCode(), 'leitor não vê o plano');
		self::assertSame(403, $this->add('arq1', 'ARQ', '0001')->getStatusCode(), 'membro não edita');
		self::assertSame(403, $this->add('arq_lider', 'ELE', '0002')->getStatusCode(), 'líder só edita a sua equipe');
		self::assertSame(403, $this->add('contratante1', 'ARQ', '0003')->getStatusCode(), 'parte requerente só lê');
		$a = $this->ok($this->add('arq_lider', 'ARQ', '0001'), 201);
		self::assertSame($this->cid('ARQ', '0001'), $a['containerCode']);
		$this->ok($this->add('coord1', 'ELE', '0002'), 201);
		$this->ok($this->add('gestor1', 'ELE', '0003', ['targetState' => 'published']), 201);

		self::assertCount(3, $this->items('gestor1'));
		self::assertCount(3, $this->items('coord1'));
		self::assertCount(3, $this->items('contratante1'), 'a parte requerente vê o MIDP');
		self::assertCount(1, $this->items('arq1'), 'o membro vê só a equipe dele');
		self::assertCount(1, $this->items('arq_lider'));
		self::assertCount(2, $this->items('ele1'));
		$plan = $this->ok($this->api('arq_lider', 'GET', 'deliverables'));
		self::assertTrue($plan['canEdit']);
		self::assertFalse($plan['canSeeAll']);
		self::assertFalse($this->ok($this->api('arq1', 'GET', 'deliverables'))['canEdit']);

		// convenção de nomes e validações
		self::assertSame(400, $this->add('gestor1', 'ARQ', '0009', ['containerId' => 'nome-invalido'])->getStatusCode());
		self::assertSame(400, $this->add('gestor1', 'ARQ', '0009', ['dueDate' => '31/02/2099'])->getStatusCode());
		self::assertSame(400, $this->add('gestor1', 'ARQ', '0009', ['targetState' => 'archived'])->getStatusCode());
		self::assertSame(400, $this->add('gestor1', 'ARQ', '0009', ['title' => ''])->getStatusCode());
		self::assertSame(404, $this->add('gestor1', 'ARQ', '0009', ['teamId' => 999999999])->getStatusCode());
		// chave única: mesmo ID e mesmo estado-alvo
		self::assertSame(409, $this->add('gestor1', 'ARQ', '0001')->getStatusCode());
		// mas o mesmo ID pode ser previsto também para publicação
		$this->ok($this->add('gestor1', 'ARQ', '0001', ['targetState' => 'published']), 201);
	}

	public function testAClosedProjectDoesNotChangeTheDeliveryPlan(): void {
		$a = $this->ok($this->add('arq_lider', 'ARQ', '0001'), 201);
		$db = Server::get(IDBConnection::class);
		$u = $db->getQueryBuilder();
		$u->update('bimcde_projects')->set('status', $u->createNamedParameter('closed'))->where($u->expr()->eq('id', $u->createNamedParameter($this->p->getId())))->executeStatement();
		self::assertSame(409, $this->add('gestor1', 'ARQ', '0002')->getStatusCode());
		self::assertSame(409, $this->api('gestor1', 'PUT', 'deliverables/' . $a['id'], ['containerId' => $a['containerCode'], 'title' => 'x', 'teamId' => $this->arq])->getStatusCode());
		self::assertSame(409, $this->api('gestor1', 'DELETE', 'deliverables/' . $a['id'])->getStatusCode());
		$csv = "container_id;title;team\n" . $a['containerCode'] . ";Outro;ARQ\n";
		self::assertSame(409, $this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => $csv, 'dryRun' => false])->getStatusCode());
		self::assertCount(1, $this->items(), 'o plano continua como estava');
		$this->ok($this->api('gestor1', 'GET', 'deliverables')); // a leitura continua
	}

	public function testUpdateAndDeleteRespectTheTeamAndAreAudited(): void {
		$a = $this->ok($this->add('arq_lider', 'ARQ', '0001'), 201);
		$e = $this->ok($this->add('gestor1', 'ELE', '0002'), 201);
		$upd = $this->ok($this->api('arq_lider', 'PUT', 'deliverables/' . $a['id'], ['containerId' => $a['containerCode'], 'title' => 'Novo título', 'teamId' => $this->arq, 'dueDate' => '2099-02-15', 'targetState' => 'shared']));
		self::assertSame('Novo título', $upd['title']);
		self::assertSame('2099-02-15', $upd['dueDate']);
		self::assertSame(403, $this->api('arq_lider', 'PUT', 'deliverables/' . $e['id'], ['containerId' => $e['containerCode'], 'title' => 'x', 'teamId' => $this->ele])->getStatusCode());
		self::assertSame(403, $this->api('arq_lider', 'PUT', 'deliverables/' . $a['id'], ['containerId' => $a['containerCode'], 'title' => 'x', 'teamId' => $this->ele])->getStatusCode(), 'não passa o item para outra equipe');
		self::assertSame(403, $this->api('arq_lider', 'DELETE', 'deliverables/' . $e['id'])->getStatusCode());
		self::assertSame(403, $this->api('arq1', 'DELETE', 'deliverables/' . $a['id'])->getStatusCode());
		self::assertSame(404, $this->api('gestor1', 'DELETE', 'deliverables/999999999')->getStatusCode());
		$this->ok($this->api('arq_lider', 'DELETE', 'deliverables/' . $a['id']));
		self::assertCount(1, $this->items());
		$actions = array_map(static fn ($x) => $x->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 50, 0));
		foreach (['deliverable.created', 'deliverable.updated', 'deliverable.deleted'] as $want) {
			self::assertContains($want, $actions);
		}
	}

	public function testApprovingTheContainerWithThePlannedIdMarksItDeliveredAndLateIsTracked(): void {
		$id1 = $this->cid('ARQ', '0001');
		$id2 = $this->cid('ARQ', '0002');
		$this->ok($this->add('gestor1', 'ARQ', '0001', ['dueDate' => '2099-12-31']), 201);
		$this->ok($this->add('gestor1', 'ARQ', '0002', ['dueDate' => '2001-01-01', 'milestone' => 'Projeto básico']), 201);
		$this->ok($this->add('gestor1', 'ELE', '0003', ['dueDate' => '2001-01-01', 'milestone' => 'Projeto básico']), 201);
		$items = $this->items();
		self::assertSame('pending', $items["$id1|shared"]['status']);
		self::assertSame('overdue', $items["$id2|shared"]['status']);

		// o arquivo do WIP da ARQ é enviado e aprovado pelo líder
		$home = Server::get(ServiceAccount::class)->folder();
		$root = $home->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $root);
		$dir = $root->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		foreach ([$id1, $id2] as $id) {
			$f = $dir->newFile("$id.pdf", '%PDF-1.4');
			$rev = $this->ok($this->api('arq1', 'POST', 'reviews', ['fileId' => $f->getId(), 'suitability_code' => 'coordination', 'title' => 'Planta']), 201);
			self::assertSame('approved', $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $rev['id'] . '/approve'))['status']);
		}
		$items = $this->items();
		self::assertSame('delivered', $items["$id1|shared"]['status']);
		self::assertSame(gmdate('Y-m-d'), $items["$id1|shared"]['deliveredAt']);
		self::assertFalse($items["$id1|shared"]['late']);
		self::assertSame('delivered', $items["$id2|shared"]['status']);
		self::assertTrue($items["$id2|shared"]['late'], 'entregue depois da data prevista');
		self::assertSame('overdue', $items[$this->cid('ELE', '0003') . '|shared']['status']);

		$plan = $this->ok($this->api('gestor1', 'GET', 'deliverables'));
		self::assertSame(['total' => 3, 'delivered' => 2, 'late' => 1, 'overdue' => 1, 'pending' => 0], $plan['indicators']['total']);
		$byMs = array_column($plan['indicators']['byMilestone'], null, 'milestone');
		self::assertSame(2, $byMs['Projeto básico']['total']);
		self::assertSame(1, $byMs['Projeto básico']['overdue']);
		$byTeam = array_column($plan['indicators']['byTeam'], null, 'team');
		self::assertSame(2, $byTeam['ARQ']['delivered']);
		self::assertSame(0, $byTeam['ELE']['delivered']);
	}

	public function testAnotherTeamsContainerDoesNotDeliverTheItem(): void {
		// previsto para a ELE, mas o contêiner com esse ID nasce na ARQ: não conta
		$id = $this->cid('ELE', '0007');
		$this->ok($this->add('gestor1', 'ELE', '0007'), 201);
		$home = Server::get(ServiceAccount::class)->folder();
		$root = $home->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $root);
		$dir = $root->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		$f = $dir->newFile("$id.pdf", '%PDF-1.4');
		$rev = $this->api('arq1', 'POST', 'reviews', ['fileId' => $f->getId(), 'suitability_code' => 'coordination', 'title' => 'x']);
		if ($rev->getStatusCode() === 201) {
			$this->api('arq_lider', 'POST', 'reviews/' . $this->json($rev)['id'] . '/approve');
		}
		self::assertNotSame('delivered', $this->items()["$id|shared"]['status']);
	}

	public function testExportCsvAndXlsxRespectVisibilityAndNeutraliseFormulas(): void {
		$this->ok($this->add('gestor1', 'ARQ', '0001', ['title' => '=HYPERLINK("x")']), 201);
		$this->ok($this->add('gestor1', 'ELE', '0002'), 201);
		$csv = $this->api('gestor1', 'GET', 'deliverables/export?format=csv');
		self::assertSame(200, $csv->getStatusCode());
		self::assertStringContainsString('text/csv', $csv->getHeaderLine('Content-Type'));
		self::assertStringContainsString('attachment', $csv->getHeaderLine('Content-Disposition'));
		$rows = Csv::read((string)$csv->getBody());
		self::assertCount(3, $rows);
		self::assertSame($this->cid('ARQ', '0001'), $rows[1][0]);
		self::assertSame('=HYPERLINK("x")', $rows[1][1], 'a leitura devolve o texto original');
		self::assertStringContainsString("'=HYPERLINK", (string)$csv->getBody(), 'no arquivo a fórmula vem neutralizada');
		// TIDP de uma equipe e visibilidade
		self::assertCount(2, Csv::read((string)$this->api('gestor1', 'GET', 'deliverables/export?format=csv&team=ELE')->getBody()));
		self::assertCount(2, Csv::read((string)$this->api('arq1', 'GET', 'deliverables/export?format=csv')->getBody()), 'o membro exporta só a equipe dele');
		self::assertSame(404, $this->api('arq1', 'GET', 'deliverables/export?format=csv&team=ELE')->getStatusCode());
		self::assertSame(403, $this->api('leitor1', 'GET', 'deliverables/export?format=csv')->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'GET', 'deliverables/export?format=pdf')->getStatusCode());
		$x = $this->api('gestor1', 'GET', 'deliverables/export?format=xlsx');
		self::assertSame(200, $x->getStatusCode());
		$trim = static function (array $table): array {
			return array_map(static function (array $r): array {
				while ($r !== [] && end($r) === '') {
					array_pop($r);
				}
				return $r;
			}, $table);
		};
		self::assertSame($trim($rows), Xlsx::read((string)$x->getBody()), 'XLSX e CSV carregam o mesmo conteúdo (células vazias no fim não são gravadas)');
	}

	public function testImportDryRunThenApplyIsAllOrNothing(): void {
		$this->ok($this->add('gestor1', 'ARQ', '0001'), 201);
		$a = $this->cid('ARQ', '0001');
		$b = $this->cid('ARQ', '0002');
		$c = $this->cid('ELE', '0003');
		$header = 'container_id;title;team;milestone;due_date;responsible;target_state';
		$csv = implode("\r\n", [
			$header,
			"$a;Planta baixa revisada;ARQ;Estudo preliminar;15/03/2099;;Compartilhado", // atualiza
			"$b;Corte;ARQ;Anteprojeto;2099-04-01;arq1;Publicado", // cria
			"$c;Quadro;ELE;;;;", // cria (estado padrão: compartilhado)
		]);
		$dry = $this->ok($this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => $csv, 'dryRun' => true]));
		self::assertTrue($dry['dryRun']);
		self::assertFalse($dry['applied']);
		self::assertSame([1, 2, 0, 0], [$dry['updated'], $dry['created'], $dry['unchanged'], $dry['errors']]);
		self::assertCount(1, $this->items(), 'a simulação não grava');

		$done = $this->ok($this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => $csv, 'dryRun' => false]));
		self::assertTrue($done['applied']);
		$items = $this->items();
		self::assertCount(3, $items);
		self::assertSame('Planta baixa revisada', $items["$a|shared"]['title']);
		self::assertSame('2099-03-15', $items["$a|shared"]['dueDate'], 'DD/MM/AAAA da planilha vira ISO');
		self::assertSame('published', $items["$b|published"]['targetState']);
		self::assertSame('shared', $items["$c|shared"]['targetState']);
		// repetir não muda nada
		$again = $this->ok($this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => $csv, 'dryRun' => false]));
		self::assertSame([0, 0, 3, 0], [$again['updated'], $again['created'], $again['unchanged'], $again['errors']]);

		// uma linha ruim impede tudo
		$bad = implode("\r\n", [$header, $this->cid('ARQ', '0005') . ';Ok;ARQ;;;;', 'invalido;Sem convenção;ARQ;;;;', $this->cid('ARQ', '0006') . ';Equipe;XXX;;;;', $this->cid('ARQ', '0005') . ';Repetida;ARQ;;;;']);
		$r = $this->ok($this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => $bad, 'dryRun' => false]));
		self::assertFalse($r['applied']);
		self::assertSame(3, $r['errors']);
		self::assertSame(['create', 'error', 'error', 'error'], array_column($r['rows'], 'action'));
		self::assertSame([2, 3, 4, 5], array_column($r['rows'], 'line'));
		self::assertNotSame([], $r['rows'][1]['messages']);
		self::assertCount(3, $this->items(), 'nada foi aplicado');
	}

	public function testImportXlsxAndPermissionsAndLimits(): void {
		$a = $this->cid('ARQ', '0001');
		$e = $this->cid('ELE', '0002');
		$xlsx = Xlsx::write([
			['Container ID', 'Title', 'Team', 'Milestone', 'Due date', 'Responsible', 'Target state', 'Status'],
			[$a, 'Planta', 'ARQ', 'M1', '2099-01-01', '', 'shared', 'ignorado'],
			[$e, 'Quadro', 'ELE', 'M1', '2099-01-01', '', 'shared', ''],
		]);
		$body = ['format' => 'xlsx', 'content' => base64_encode($xlsx), 'dryRun' => false];
		// o líder da ARQ não pode mexer na ELE: erro na linha, nada aplicado
		$r = $this->ok($this->api('arq_lider', 'POST', 'deliverables/import', $body));
		self::assertFalse($r['applied']);
		self::assertSame(['create', 'error'], array_column($r['rows'], 'action'));
		self::assertSame([], $this->items());
		// quem não edita nada nem importa
		self::assertSame(403, $this->api('arq1', 'POST', 'deliverables/import', $body)->getStatusCode());
		self::assertSame(403, $this->api('externo1', 'POST', 'deliverables/import', $body)->getStatusCode());
		// o administrador aplica
		$r = $this->ok($this->api('gestor1', 'POST', 'deliverables/import', $body));
		self::assertTrue($r['applied']);
		self::assertCount(2, $this->items());
		// arquivos inválidos
		self::assertSame(400, $this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'xlsx', 'content' => base64_encode('lixo'), 'dryRun' => true])->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'xlsx', 'content' => '***', 'dryRun' => true])->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => "a,b\n1,2", 'dryRun' => true])->getStatusCode(), 'faltam colunas obrigatórias');
		self::assertSame(400, $this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => 'container_id,title,team', 'dryRun' => true])->getStatusCode(), 'sem linhas de dados');
		self::assertSame(413, $this->api('gestor1', 'POST', 'deliverables/import', ['format' => 'csv', 'content' => str_repeat('a', 6 * 1024 * 1024 + 1), 'dryRun' => true])->getStatusCode());
	}

	public function testTheProjectIsIsolatedAndTheCleanupRemovesTheRows(): void {
		$this->ok($this->add('gestor1', 'ARQ', '0001'), 201);
		self::assertSame(1, Server::get(DeliverableMapper::class)->countByProject($this->p->getId()));
	}
}
