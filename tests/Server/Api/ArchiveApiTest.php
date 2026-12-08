<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use GuzzleHttp\Psr7\Response;
use OCA\BimCde\Db\AuditEntryMapper;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Permission;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IDBConnection;
use OCP\Server;
use OCP\Share\IManager as IShareManager;

/**
 * Etapa 5.6: arquivar um contêiner (administrador), prazo de retenção e encerramento da obra, pela rota do
 * app, no banco e nos arquivos reais; e, depois de encerrada, a matriz WebDAV (ninguém escreve).
 */
class ArchiveApiTest extends BcfApiTestCase {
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

	private function at(string $path): ?File {
		$root = $this->root();
		$n = $root->nodeExists($path) ? $root->get($path) : null;
		return $n instanceof File ? $n : null;
	}

	private function container(int $id): \OCA\BimCde\Db\Container {
		return Server::get(ContainerMapper::class)->find($id);
	}

	/** Leva um arquivo do WIP até Compartilhado. @return int o id do contêiner */
	private function shared(string $team, string $n, string $content): int {
		$dir = $this->root()->get('WIP/' . $team);
		self::assertInstanceOf(Folder::class, $dir);
		$name = $this->cname($team, $n);
		$file = $dir->nodeExists("$name.ifc") ? $dir->get("$name.ifc") : $dir->newFile("$name.ifc", '');
		self::assertInstanceOf(File::class, $file);
		$file->putContent($content);
		[$member, $lead] = $team === 'ARQ' ? ['arq1', 'arq_lider'] : ['ele1', 'ele_lider'];
		$review = $this->ok($this->api($member, 'POST', 'reviews', ['fileId' => $file->getId(), 'suitability_code' => 'coordination', 'title' => "Item $n"]), 201);
		$this->ok($this->api($lead, 'POST', 'reviews/' . $review['id'] . '/approve'));
		return Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name)->getId();
	}

	/** Leva o contêiner de Compartilhado a Publicado por um pacote. */
	private function published(string $team, string $n, string $content): int {
		$id = $this->shared($team, $n, $content);
		$pkg = $this->ok($this->api('coord1', 'POST', 'packages', ['title' => 'Entrega', 'containerIds' => [$id]]), 201);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/authorize'));
		$this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept'));
		self::assertSame('published', $this->container($id)->getState());
		return $id;
	}

	public function testTheAdminArchivesAPublishedContainerAndItsCopiesMoveToTheArchive(): void {
		$id = $this->published('ARQ', '0001', 'planta v1');
		$name = $this->cname('ARQ', '0001') . '.ifc';
		$shared = $this->at("Obra/01_COMPARTILHADO/ARQ/$name");
		$published = $this->at("Obra/02_PUBLICADO/ARQ/$name");
		self::assertNotNull($shared);
		self::assertNotNull($published);
		$publishedId = $published->getId();

		$c = $this->ok($this->api('gestor1', 'POST', "containers/$id/archive", ['reason' => 'fim do contrato']));
		self::assertSame('archived', $c['state']);
		self::assertSame(1, $c['archivedRev']);

		// as cópias vigentes saíram das áreas ativas e estão no arquivo, com o conteúdo conferido
		self::assertNull($this->at("Obra/01_COMPARTILHADO/ARQ/$name"));
		self::assertNull($this->at("Obra/02_PUBLICADO/ARQ/$name"));
		$dir = 'Obra/03_ARQUIVADO/ARQ/' . $this->cname('ARQ', '0001');
		self::assertSame('planta v1', $this->at("$dir/C01/$name")?->getContent());
		self::assertSame('planta v1', $this->at("$dir/P01/$name")?->getContent());
		self::assertSame($publishedId, $this->at("$dir/P01/$name")?->getId(), 'renomeação: o arquivo é o mesmo');

		$row = array_values(array_filter(Server::get(ContainerRevisionMapper::class)->findByContainer($id), static fn ($r) => $r->getDecision() === 'archived'));
		self::assertCount(1, $row);
		self::assertSame('fim do contrato', $row[0]->getComment());
		self::assertSame('gestor1', $row[0]->getActorUid());
		self::assertNotEmpty(array_filter(Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 200), static fn ($a) => $a->getAction() === 'container.archived'));

		// arquivado é definitivo
		self::assertSame(409, $this->api('gestor1', 'POST', "containers/$id/archive")->getStatusCode());
	}

	public function testOnlyTheAdminCanArchive(): void {
		$id = $this->shared('ARQ', '0002', 'x');
		foreach (['arq_lider', 'arq1', 'coord1', 'contratante1', 'leitor1'] as $user) {
			self::assertSame(403, $this->api($user, 'POST', "containers/$id/archive")->getStatusCode(), $user);
		}
		self::assertSame(403, $this->api('externo1', 'POST', "containers/$id/archive")->getStatusCode());
		self::assertSame('shared', $this->container($id)->getState());
	}

	public function testAContainerWithWorkInProgressInTheFlowIsNotArchived(): void {
		$id = $this->shared('ELE', '0003', 'eletrica v1');
		// pacote em andamento
		$pkg = $this->ok($this->api('coord1', 'POST', 'packages', ['title' => 'E', 'containerIds' => [$id]]), 201);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		self::assertSame(409, $this->api('gestor1', 'POST', "containers/$id/archive")->getStatusCode());
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/reject', ['reason' => 'não']));
		// pedido de revisão aberto (nova revisão)
		$wip = $this->at('WIP/ELE/' . $this->cname('ELE', '0003') . '.ifc');
		self::assertNotNull($wip);
		$wip->putContent('eletrica v2');
		$this->ok($this->api('ele1', 'POST', 'reviews', ['fileId' => $wip->getId(), 'suitability_code' => 'coordination', 'title' => 'Item']), 201);
		self::assertSame(409, $this->api('gestor1', 'POST', "containers/$id/archive")->getStatusCode());
		self::assertSame('shared', $this->container($id)->getState());
		self::assertNotNull($this->at('Obra/01_COMPARTILHADO/ELE/' . $this->cname('ELE', '0003') . '.ifc'), 'nada foi movido');
	}

	public function testATamperedFileBlocksTheArchiveAndNothingMoves(): void {
		$id = $this->shared('ARQ', '0004', 'original');
		$name = $this->cname('ARQ', '0004') . '.ifc';
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name")?->putContent('adulterado');
		self::assertSame(409, $this->api('gestor1', 'POST', "containers/$id/archive")->getStatusCode());
		self::assertSame('shared', $this->container($id)->getState());
		self::assertSame('adulterado', $this->at("Obra/01_COMPARTILHADO/ARQ/$name")?->getContent());
		self::assertNull($this->at('Obra/03_ARQUIVADO/ARQ/' . $this->cname('ARQ', '0004') . "/C01/$name"));
	}

	public function testArchivingDoesNotClaimAContainerWhoseRevisionMovedDuringTheCopy(): void {
		// o arquivamento calcula o plano sobre a revisão lida no início; se uma aprovação leva o contêiner
		// à revisão seguinte durante a cópia, o registro final seria da revisão errada: a troca recusa
		$id = $this->shared('ARQ', '0006', 'v1');
		$mapper = Server::get(ContainerMapper::class);
		$readAtTheStart = $mapper->find($id);
		self::assertSame(1, $readAtTheStart->getSharedRev());

		$db = Server::get(IDBConnection::class);
		$qb = $db->getQueryBuilder();
		$qb->update('bimcde_containers')->set('shared_rev', $qb->createNamedParameter(2, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();

		self::assertFalse($mapper->claimState($id, 'shared', 'archived', $readAtTheStart->getSharedRev(), $readAtTheStart->getPublishedRev()));
		self::assertSame('shared', $this->container($id)->getState(), 'nada foi arquivado');
		self::assertTrue($mapper->claimState($id, 'shared', 'shared', 2, 0), 'com a revisão atual a troca vale');
	}

	public function testTheRetentionPeriodIsInformativeAndWarnsBeforeTheExpiry(): void {
		$a = $this->shared('ARQ', '0005', 'a');
		$b = $this->shared('ARQ', '0006', 'b');
		$this->ok($this->api('gestor1', 'POST', "containers/$a/archive"));
		$this->ok($this->api('gestor1', 'POST', "containers/$b/archive"));

		self::assertSame(0, $this->ok($this->api('gestor1', 'GET', 'retention'))['years']);
		self::assertSame(403, $this->api('coord1', 'PUT', 'retention', ['years' => 1])->getStatusCode());
		self::assertSame(400, $this->api('gestor1', 'PUT', 'retention', ['years' => 101])->getStatusCode());
		self::assertSame(403, $this->api('arq1', 'GET', 'retention')->getStatusCode());
		$r = $this->ok($this->api('gestor1', 'PUT', 'retention', ['years' => 1]));
		self::assertSame(1, $r['years']);
		self::assertSame(0, $r['expired'] + $r['expiring']);
		self::assertSame(1, $this->ok($this->api('coord1', 'GET', 'retention'))['years'], 'a parte líder pode ver');

		// retroage o arquivamento (a tabela é somente inserção para o app; o teste a ajusta direto)
		$db = Server::get(IDBConnection::class);
		$set = function (int $cid, int $days) use ($db): void {
			$qb = $db->getQueryBuilder();
			$qb->update('bimcde_container_revisions')->set('decided_at', $qb->createNamedParameter(time() - $days * 86400))
				->where($qb->expr()->eq('container_id', $qb->createNamedParameter($cid)))
				->andWhere($qb->expr()->eq('decision', $qb->createNamedParameter('archived')))
				->executeStatement();
		};
		$set($a, 400); // venceu há ~35 dias
		$set($b, 300); // vence em ~65 dias (dentro dos 90 de aviso)
		$r = $this->ok($this->api('gestor1', 'GET', 'retention'));
		self::assertSame(1, $r['expired']);
		self::assertSame(1, $r['expiring']);
		$by = array_column($r['items'], 'status', 'id');
		self::assertSame('expired', $by[$a]);
		self::assertSame('expiring', $by[$b]);
		self::assertSame($a, $r['items'][0]['id'], 'o que vence primeiro vem primeiro');

		// o prazo é só informativo: os contêineres continuam arquivados e intactos
		self::assertSame('archived', $this->container($a)->getState());
		self::assertNotNull($this->at('Obra/03_ARQUIVADO/ARQ/' . $this->cname('ARQ', '0005') . '/C01/' . $this->cname('ARQ', '0005') . '.ifc'));

		// sem prazo, nada vence
		$r = $this->ok($this->api('gestor1', 'PUT', 'retention', ['years' => 0]));
		self::assertSame(0, $r['expired'] + $r['expiring']);
	}

	public function testAClosedProjectIsReadOnlyForEveryone(): void {
		$id = $this->published('ARQ', '0007', 'planta');
		$wipName = $this->cname('ARQ', '0008') . '.ifc';
		$this->root()->get('WIP/ARQ')->newFile($wipName, 'rascunho de trabalho');
		$code = $this->p->getCode();

		// trabalho em aberto impede
		$open = $this->shared('ELE', '0009', 'e1');
		$pkg = $this->ok($this->api('coord1', 'POST', 'packages', ['title' => 'E', 'containerIds' => [$open]]), 201);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		$st = $this->ok($this->api('gestor1', 'GET', 'closure'));
		self::assertFalse($st['canClose']);
		self::assertNotEmpty($st['blockers']);
		self::assertSame(409, $this->api('gestor1', 'POST', 'close')->getStatusCode());
		self::assertSame(403, $this->api('coord1', 'POST', 'close')->getStatusCode());
		self::assertSame(403, $this->api('coord1', 'GET', 'closure')->getStatusCode());
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/reject', ['reason' => 'depois']));

		// antes de encerrar, escreve-se no WIP e na gestão
		self::assertSame(201, $this->put('ele1', "CDE/$code – Em andamento – ELE/antes.txt", 'x'));
		self::assertSame(201, $this->put('coord1', "CDE/$code – Gestão/antes.txt", 'x'));

		$r = $this->ok($this->api('gestor1', 'POST', 'close', ['reason' => 'obra entregue']));
		self::assertSame([], $r['warnings']);
		self::assertTrue($r['complete']);
		self::assertTrue($r['closed']);
		self::assertSame('closed', Server::get(ProjectMapper::class)->find($this->p->getId())->getStatus());

		// os compartilhamentos nativos só leem, e o registro do app concorda
		$shares = Server::get(IShareManager::class);
		$rows = Server::get(ProjectShareMapper::class)->findByProject($this->p->getId());
		self::assertNotEmpty($rows);
		foreach ($rows as $row) {
			self::assertSame(Permission::READ, $row->getPermissions());
			self::assertSame(Permission::READ, $shares->getShareById('ocinternal:' . $row->getNcShareId())->getPermissions());
		}

		// o WIP foi copiado para o arquivo e o relatório final está na gestão
		self::assertSame('rascunho de trabalho', $this->at("Obra/03_ARQUIVADO/_WIP/ARQ/$wipName")?->getContent());
		self::assertSame('x', $this->at('Obra/03_ARQUIVADO/_WIP/ELE/antes.txt')?->getContent());
		$report = $this->at("Obra/00_GESTAO/$code-final-report.pdf");
		self::assertNotNull($report);
		self::assertStringStartsWith('%PDF-1.4', $report->getContent());
		self::assertSame($report->getId(), $r['closure']['report']);

		// matriz WebDAV: ninguém escreve em lugar nenhum da obra, e todos continuam lendo
		$cde = "CDE/$code – CDE";
		self::assertSame(403, $this->put('ele1', "CDE/$code – Em andamento – ELE/depois.txt", 'x'));
		self::assertSame(403, $this->put('arq1', "CDE/$code – Em andamento – ARQ/depois.txt", 'x'));
		self::assertSame(403, $this->delete('ele1', "CDE/$code – Em andamento – ELE/antes.txt"));
		self::assertSame(403, $this->put('coord1', "CDE/$code – Gestão/depois.txt", 'x'));
		self::assertSame(403, $this->put('coord1', "CDE/$code – Referência/depois.txt", 'x'));
		self::assertSame(403, $this->put('gestor1', "$cde/00_GESTAO/depois.txt", 'x'));
		self::assertSame(403, $this->put('ele1', "$cde/01_COMPARTILHADO/ELE/depois.txt", 'x'));
		self::assertSame(403, $this->put('leitor1', "CDE/$code – Publicado/depois.txt", 'x'));
		self::assertSame('x', $this->get('ele1', "CDE/$code – Em andamento – ELE/antes.txt"));
		self::assertSame('x', $this->get('ele1', "$cde/00_GESTAO/antes.txt"));

		// o fluxo recusa trabalho novo, e encerrar de novo é conflito
		self::assertSame(409, $this->api('coord1', 'POST', 'packages', ['title' => 'Z', 'containerIds' => [$id]])->getStatusCode());
		self::assertSame(409, $this->api('gestor1', 'POST', 'close')->getStatusCode());
		self::assertSame(409, $this->api('gestor1', 'POST', "containers/$id/archive")->getStatusCode());
		$this->ok($this->api('gestor1', 'GET', 'retention'));
	}

	public function testARequestStillBeingFrozenBlocksTheClosureAndFailsIfTheProjectClosesAnyway(): void {
		$config = \OCP\Server::get(\OCP\IAppConfig::class);
		$config->setValueInt('bimcde', 'review_async_bytes', 1);
		try {
			$file = $this->root()->get('WIP/ARQ')->newFile($this->cname('ARQ', '0020') . '.ifc', 'dados para congelar');
			// direto pelo serviço: a configuração do app fica em cache no Apache por alguns segundos
			$submitted = Server::get(\OCA\BimCde\Service\ReviewService::class)->submit($this->p, 'arq1', $file->getId(), ['suitability_code' => 'coordination']);
			$review = ['id' => $submitted->getId(), 'status' => $submitted->getStatus()];
		} finally {
			$config->deleteKey('bimcde', 'review_async_bytes');
		}
		self::assertSame('freezing', $review['status']);
		$st = $this->ok($this->api('gestor1', 'GET', 'closure'));
		self::assertFalse($st['canClose'], 'um pedido ainda congelando impede o encerramento');
		self::assertSame(409, $this->api('gestor1', 'POST', 'close')->getStatusCode());

		// se a obra for encerrada por outro caminho, o job não deixa o pedido pendente numa obra fechada
		$db = Server::get(IDBConnection::class);
		$u = $db->getQueryBuilder();
		$u->update('bimcde_projects')->set('status', $u->createNamedParameter('closed'))->where($u->expr()->eq('id', $u->createNamedParameter($this->p->getId())))->executeStatement();
		try {
			Server::get(\OCA\BimCde\Service\ReviewService::class)->process((int)$review['id']);
		} catch (\OCA\BimCde\Exception\ProjectException) {
			// o congelamento falha e avisa; o que importa é o estado do pedido
		}
		self::assertSame('failed', Server::get(\OCA\BimCde\Db\ReviewMapper::class)->find((int)$review['id'])->getStatus());
	}

	public function testRepairKeepsTheSharesReadOnlyOfAClosedProject(): void {
		$this->published('ARQ', '0010', 'x');
		$this->ok($this->api('gestor1', 'POST', 'close'));
		$out = Server::get(\OCA\BimCde\Service\RepairService::class)->repair(Server::get(ProjectMapper::class)->find($this->p->getId()), false, false, 'gestor1');
		self::assertSame([], array_values(array_filter($out, static fn (array $f) => $f['check'] === 'shares')), 'o reparo não encontra nada a corrigir nos compartilhamentos');
		foreach (Server::get(ProjectShareMapper::class)->findByProject($this->p->getId()) as $row) {
			self::assertSame(Permission::READ, $row->getPermissions());
		}
	}
}
