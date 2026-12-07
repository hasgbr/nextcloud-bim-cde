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
use OCA\BimCde\Db\PackageItemMapper;
use OCA\BimCde\Db\PackageMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\PackageService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 5.5: decisão B (pacote de entrega → autorizar → aceitar) pela rota do app, no banco e nos
 * arquivos reais: congelamento dos itens, decisão do pacote inteiro, publicação com arquivamento do
 * publicado anterior, papéis por fase, trava dos contêineres, falhas injetadas e retomada.
 *
 * Usuários do seed: arq1/ele1 (membros), arq_lider/ele_lider (líderes), coord1 (lead), contratante1
 * (appointing), gestor1 (admin), leitor1, externo1.
 */
class PackageApiTest extends BcfApiTestCase {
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

	protected function tearDown(): void {
		Server::get(IAppConfig::class)->deleteKey('bimcde', 'review_async_bytes');
		parent::tearDown();
	}

	private function api(string $user, string $method, string $path, ?array $body = null, bool $project = true): Response {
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

	/**
	 * Leva um arquivo do WIP até Compartilhado (envio pelo membro, aprovação pelo líder).
	 *
	 * @return int o id do contêiner
	 */
	private function shared(string $team, string $n, string $content, string $ext = 'ifc'): int {
		$dir = $this->root()->get('WIP/' . $team);
		self::assertInstanceOf(Folder::class, $dir);
		$name = $this->cname($team, $n);
		$file = $dir->nodeExists("$name.$ext") ? $dir->get("$name.$ext") : $dir->newFile("$name.$ext", '');
		self::assertInstanceOf(File::class, $file);
		$file->putContent($content);
		[$member, $lead] = $team === 'ARQ' ? ['arq1', 'arq_lider'] : ['ele1', 'ele_lider'];
		$review = $this->ok($this->api($member, 'POST', 'reviews', ['fileId' => $file->getId(), 'suitability_code' => 'coordination', 'title' => "Item $n"]), 201);
		$this->ok($this->api($lead, 'POST', 'reviews/' . $review['id'] . '/approve'));
		return Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name)->getId();
	}

	private function container(int $id): \OCA\BimCde\Db\Container {
		return Server::get(ContainerMapper::class)->find($id);
	}

	/** @param list<int> $ids @return array<string, mixed> */
	private function draft(string $user, array $ids, string $title = 'Entrega 1'): array {
		return $this->ok($this->api($user, 'POST', 'packages', ['title' => $title, 'milestone' => 'Projeto básico', 'containerIds' => $ids]), 201);
	}

	/** Envia e autoriza um pacote, deixando-o aguardando a aceitação. @return array<string, mixed> */
	private function authorized(array $ids, string $title = 'Entrega 1'): array {
		$pkg = $this->draft('coord1', $ids, $title);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		return $this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/authorize', ['comment' => 'conferido']));
	}

	public function testHappyPathFreezesAuthorizesAcceptsAndPublishes(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		$candidates = array_column($this->ok($this->api('coord1', 'GET', 'packages'))['candidates'], 'id');
		self::assertEqualsCanonicalizing([$a, $e], $candidates);

		$pkg = $this->draft('coord1', [$a, $e]);
		self::assertSame('draft', $pkg['status']);
		self::assertTrue($pkg['actions']['submit']);
		self::assertFalse($pkg['actions']['authorize']);
		$sent = $this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		self::assertSame('submitted', $sent['status']);
		self::assertSame(hash('sha256', 'planta v1'), $sent['items'][0]['sha256']);
		self::assertSame(1, $sent['items'][0]['revNumber']);
		self::assertNotContains($a, array_column($this->ok($this->api('coord1', 'GET', 'packages'))['candidates'], 'id'), 'reservado pelo pacote');

		self::assertSame('authorized', $this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/authorize', ['comment' => 'ok']))['status']);
		$done = $this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept', ['comment' => 'aceito']));
		self::assertSame('accepted', $done['status']);
		self::assertSame('contratante1', $done['decidedBy']);
		self::assertSame('P01', $done['items'][0]['publishedCode'] ?? null, 'gestor/coord em pt_BR vê P01');

		self::assertSame('planta v1', $this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc')?->getContent());
		self::assertSame('eletrica v1', $this->at('Obra/02_PUBLICADO/ELE/' . $this->cname('ELE', '0002') . '.ifc')?->getContent());
		self::assertNotNull($this->at('Obra/01_COMPARTILHADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc'), 'a revisão compartilhada continua');
		$c = $this->container($a);
		self::assertSame('published', $c->getState());
		self::assertSame(1, $c->getPublishedRev());
		self::assertNotNull($c->getFileidPublished());
		$decisions = array_map(static fn ($r) => $r->getDecision(), array_reverse(Server::get(ContainerRevisionMapper::class)->findByContainer($a)));
		self::assertSame(['submitted', 'approved', 'authorized', 'accepted'], $decisions);
		self::assertNull(Server::get(PackageItemMapper::class)->findOpenByContainer($a), 'lugar liberado');
		self::assertSame([], $this->ok($this->api('coord1', 'GET', 'packages'))['candidates']);

		$actions = array_map(static fn ($x) => $x->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 200, 0));
		foreach (['package.created', 'package.submitted', 'package.authorized', 'package.item_published', 'package.accepted'] as $expected) {
			self::assertContains($expected, $actions);
		}

		// o leitor vê o contêiner publicado e nenhum pacote
		self::assertSame([], $this->ok($this->api('leitor1', 'GET', 'packages'))['items']);
	}

	public function testTheTransmittalListsEveryIdWithTheirChecksums(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		$pkg = $this->authorized([$a, $e], 'Entrega com acentuação');
		self::assertSame(404, $this->api('coord1', 'GET', 'packages/999999999/transmittal')->getStatusCode());
		$this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept'));
		$r = $this->api('coord1', 'GET', 'packages/' . $pkg['id'] . '/transmittal');
		self::assertSame(200, $r->getStatusCode());
		self::assertSame('application/pdf', $r->getHeaderLine('Content-Type'));
		$pdf = (string)$r->getBody();
		self::assertStringStartsWith('%PDF-', $pdf);
		$file = tempnam(sys_get_temp_dir(), 'pkg') . '.pdf';
		file_put_contents($file, $pdf);
		$text = (string)shell_exec('pdftotext -layout ' . escapeshellarg($file) . ' - 2>/dev/null');
		@unlink($file);
		if ($text === '') {
			$text = $pdf; // sem pdftotext: o fluxo de texto do PDF não é comprimido
		}
		foreach ([$this->cname('ARQ', '0001'), $this->cname('ELE', '0002'), hash('sha256', 'planta v1'), hash('sha256', 'eletrica v1'), 'Entrega com'] as $needle) {
			self::assertStringContainsString($needle, $text);
		}
		// rascunho não tem relatório
		$draft = $this->draft('coord1', []);
		self::assertSame(400, $this->api('coord1', 'GET', 'packages/' . $draft['id'] . '/transmittal')->getStatusCode());
	}

	public function testEachPhaseHasItsOwnRole(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		// membro de equipe não monta pacote; externo nem vê a obra
		self::assertSame(403, $this->api('arq1', 'POST', 'packages', ['title' => 'x', 'containerIds' => [$a]])->getStatusCode());
		self::assertSame(403, $this->api('externo1', 'GET', 'packages')->getStatusCode());
		// o líder de equipe só põe contêineres da própria equipe
		self::assertSame(403, $this->api('arq_lider', 'POST', 'packages', ['title' => 'x', 'containerIds' => [$a, $e]])->getStatusCode());
		$own = $this->ok($this->api('arq_lider', 'POST', 'packages', ['title' => 'Só ARQ', 'containerIds' => [$a]]), 201);
		self::assertTrue($own['actions']['submit']);
		self::assertSame(404, $this->api('ele_lider', 'GET', 'packages/' . $own['id'])->getStatusCode(), 'rascunho alheio não aparece');
		$sent = $this->ok($this->api('arq_lider', 'POST', 'packages/' . $own['id'] . '/submit'));
		self::assertSame('submitted', $sent['status']);
		// o contratante ainda não vê o pacote e não autoriza; o líder da equipe não autoriza
		self::assertSame(404, $this->api('contratante1', 'GET', 'packages/' . $own['id'])->getStatusCode());
		self::assertSame(403, $this->api('contratante1', 'POST', 'packages/' . $own['id'] . '/authorize')->getStatusCode());
		self::assertSame(403, $this->api('arq_lider', 'POST', 'packages/' . $own['id'] . '/authorize')->getStatusCode());
		self::assertSame(403, $this->api('gestor1', 'POST', 'packages/' . $own['id'] . '/authorize')->getStatusCode(), 'a decisão é da parte líder');
		// a coordenação autoriza; agora é a vez da parte requerente
		$this->ok($this->api('coord1', 'POST', 'packages/' . $own['id'] . '/authorize'));
		self::assertSame(409, $this->api('coord1', 'POST', 'packages/' . $own['id'] . '/authorize')->getStatusCode(), 'já autorizado');
		self::assertSame(403, $this->api('coord1', 'POST', 'packages/' . $own['id'] . '/accept')->getStatusCode());
		self::assertSame(403, $this->api('coord1', 'POST', 'packages/' . $own['id'] . '/reject', ['reason' => 'x'])->getStatusCode(), 'depois de autorizar, rejeitar é da parte requerente');
		self::assertSame('authorized', $this->ok($this->api('contratante1', 'GET', 'packages/' . $own['id']))['status']);
		self::assertSame('accepted', $this->ok($this->api('contratante1', 'POST', 'packages/' . $own['id'] . '/accept'))['status']);
		self::assertSame(409, $this->api('contratante1', 'POST', 'packages/' . $own['id'] . '/accept')->getStatusCode(), 'aceite duplicado');
	}

	public function testARejectionDecidesTheWholePackageAndFreesTheContainers(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		$pkg = $this->draft('coord1', [$a, $e]);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		self::assertSame(400, $this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/reject', [])->getStatusCode(), 'o motivo é obrigatório');
		$rej = $this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/reject', ['reason' => 'falta o memorial']));
		self::assertSame('rejected', $rej['status']);
		self::assertSame('submitted', $rej['rejectStage']);
		self::assertNull($this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc'));
		self::assertSame('shared', $this->container($a)->getState(), 'as revisões compartilhadas continuam');
		$decisions = array_map(static fn ($r) => $r->getDecision(), Server::get(ContainerRevisionMapper::class)->findByContainer($a));
		self::assertContains('rejected', $decisions);
		self::assertEqualsCanonicalizing([$a, $e], array_column($this->ok($this->api('coord1', 'GET', 'packages'))['candidates'], 'id'));
		self::assertSame(409, $this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept')->getStatusCode());

		// os mesmos contêineres entram num novo pacote, e a parte requerente também pode rejeitar
		$again = $this->authorized([$a, $e], 'Entrega 2');
		self::assertSame(400, $this->api('contratante1', 'POST', 'packages/' . $again['id'] . '/reject', ['reason' => ' '])->getStatusCode());
		$rej2 = $this->ok($this->api('contratante1', 'POST', 'packages/' . $again['id'] . '/reject', ['reason' => 'fora do escopo']));
		self::assertSame('authorized', $rej2['rejectStage']);
		self::assertSame('contratante1', $rej2['decidedBy']);
		self::assertNull($this->at('Obra/02_PUBLICADO/ELE/' . $this->cname('ELE', '0002') . '.ifc'));
		// quem recebe a rejeição da fase da requerente vê o pacote; o rejeitado na fase da líder o contratante não vê
		self::assertSame('rejected', $this->ok($this->api('contratante1', 'GET', 'packages/' . $again['id']))['status']);
		self::assertSame(404, $this->api('contratante1', 'GET', 'packages/' . $pkg['id'])->getStatusCode());
	}

	public function testAContainerInAPackageCannotChangeUnderneathIt(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$pkg = $this->draft('coord1', [$a]);
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		// um segundo pacote com o mesmo contêiner não pode ser enviado
		$other = $this->draft('coord1', [$a], 'Entrega B');
		$r = $this->api('coord1', 'POST', 'packages/' . $other['id'] . '/submit');
		self::assertSame(409, $r->getStatusCode(), (string)$r->getBody());
		self::assertSame('draft', $this->ok($this->api('coord1', 'GET', 'packages/' . $other['id']))['status']);
		// nem devolver ao WIP nem aprovar uma revisão nova
		self::assertSame(409, $this->api('arq_lider', 'POST', 'containers/' . $a . '/withdraw')->getStatusCode());
		$wip = $this->root()->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $wip);
		$file = $wip->get($this->cname('ARQ', '0001') . '.ifc');
		self::assertInstanceOf(File::class, $file);
		$file->putContent('planta v2');
		$review = $this->ok($this->api('arq1', 'POST', 'reviews', ['fileId' => $file->getId(), 'suitability_code' => 'coordination']), 201);
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews/' . $review['id'] . '/approve')->getStatusCode());
		// decidido o pacote, o líder aprova a revisão nova
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/reject', ['reason' => 'esperar a v2']));
		self::assertSame('approved', $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $review['id'] . '/approve'))['status']);
		self::assertSame(2, $this->container($a)->getSharedRev());
	}

	public function testDraftsCanBeEditedAndDeletedUntilTheyAreSent(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		$pkg = $this->draft('coord1', [$a]);
		self::assertSame(400, $this->api('coord1', 'POST', 'packages', ['title' => '  ', 'containerIds' => [$a]])->getStatusCode());
		self::assertSame(404, $this->api('coord1', 'POST', 'packages', ['title' => 'x', 'containerIds' => [999999999]])->getStatusCode());
		$upd = $this->ok($this->api('coord1', 'PUT', 'packages/' . $pkg['id'], ['title' => 'Entrega revisada', 'milestone' => '', 'containerIds' => [$a, $e]]));
		self::assertSame('Entrega revisada', $upd['title']);
		self::assertCount(2, $upd['items']);
		self::assertNull($upd['milestone']);
		self::assertSame(400, $this->api('coord1', 'POST', 'packages/' . $this->draft('coord1', [])['id'] . '/submit')->getStatusCode(), 'pacote vazio');
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		self::assertSame(409, $this->api('coord1', 'PUT', 'packages/' . $pkg['id'], ['title' => 'x', 'containerIds' => [$a]])->getStatusCode());
		self::assertSame(409, $this->api('coord1', 'DELETE', 'packages/' . $pkg['id'])->getStatusCode());
		$gone = $this->draft('coord1', [], 'Descartar');
		$this->ok($this->api('coord1', 'DELETE', 'packages/' . $gone['id']));
		self::assertSame(404, $this->api('coord1', 'GET', 'packages/' . $gone['id'])->getStatusCode());
		// só contêineres compartilhados entram
		$wip = $this->root()->get('WIP/ARQ');
		self::assertInstanceOf(Folder::class, $wip);
		$f = $wip->newFile($this->cname('ARQ', '0009') . '.ifc', 'x');
		$review = $this->ok($this->api('arq1', 'POST', 'reviews', ['fileId' => $f->getId(), 'suitability_code' => 'coordination']), 201);
		$pending = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $this->cname('ARQ', '0009'));
		self::assertSame(400, $this->api('coord1', 'POST', 'packages', ['title' => 'x', 'containerIds' => [$pending->getId()]])->getStatusCode(), (string)$review['id']);
	}

	public function testTheNextPublicationArchivesThePreviousOne(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$pkg = $this->authorized([$a]);
		$this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept'));
		// revisão compartilhada 2 e segunda publicação
		self::assertSame($a, $this->shared('ARQ', '0001', 'planta v2'));
		self::assertSame(2, $this->container($a)->getSharedRev());
		$pkg2 = $this->authorized([$a], 'Entrega 2');
		$done = $this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg2['id'] . '/accept'));
		self::assertSame('accepted', $done['status']);
		$name = $this->cname('ARQ', '0001') . '.ifc';
		self::assertSame('planta v2', $this->at("Obra/02_PUBLICADO/ARQ/$name")?->getContent());
		self::assertSame(2, $this->container($a)->getPublishedRev());
		$archived = $this->at('Obra/03_ARQUIVADO/ARQ/' . $this->cname('ARQ', '0001') . "/P01/$name");
		self::assertNotNull($archived, 'o P01 foi arquivado antes de ser substituído');
		self::assertSame('planta v1', $archived->getContent());

		// a linha do tempo abre a publicação vigente e a cópia arquivada da substituída
		$detail = $this->ok($this->api('arq1', 'GET', 'containers/' . $a));
		$accepted = array_values(array_filter($detail['history'], static fn ($h) => $h['decision'] === 'accepted'));
		self::assertCount(2, $accepted);
		// a linha do tempo vem da mais recente para a mais antiga
		[$p02, $p01] = $accepted;
		self::assertSame(2, $p02['revNumber']);
		self::assertSame($archived->getId(), $p01['fileId'], 'P01 abre a cópia arquivada');
		self::assertSame($this->at("Obra/02_PUBLICADO/ARQ/$name")?->getId(), $p02['fileId'], 'P02 abre o publicado vigente');
	}

	public function testATamperedSharedFileBlocksTheSubmissionAndTheAcceptance(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		$shared = $this->at('Obra/01_COMPARTILHADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc');
		self::assertNotNull($shared);
		$shared->putContent('adulterado fora do fluxo');
		$pkg = $this->draft('coord1', [$a, $e]);
		$r = $this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit');
		self::assertSame(409, $r->getStatusCode());
		self::assertSame('draft', $this->ok($this->api('coord1', 'GET', 'packages/' . $pkg['id']))['status'], 'nada foi congelado');
		self::assertNull(Server::get(PackageItemMapper::class)->findOpenByContainer($e));
		$shared->putContent('planta v1'); // restaurado
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/submit'));
		$this->ok($this->api('coord1', 'POST', 'packages/' . $pkg['id'] . '/authorize'));

		// adulterado depois da autorização: a verificação prévia recusa **antes** de publicar qualquer item;
		// o pacote volta a `authorized` com o motivo anotado e nada foi tocado
		$ele = $this->at('Obra/01_COMPARTILHADO/ELE/' . $this->cname('ELE', '0002') . '.ifc');
		self::assertNotNull($ele);
		$ele->putContent('adulterado depois da autorização');
		$r = $this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept');
		self::assertSame(409, $r->getStatusCode());
		$row = Server::get(PackageMapper::class)->find($pkg['id']);
		self::assertSame('authorized', $row->getStatus());
		self::assertNotNull($row->getError());
		self::assertNull($this->at('Obra/02_PUBLICADO/ELE/' . $this->cname('ELE', '0002') . '.ifc'), 'o adulterado não é publicado');
		self::assertNull($this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc'), 'nenhum item foi publicado: o pacote é decidido inteiro');
		self::assertSame(0, $this->container($a)->getPublishedRev());
		self::assertSame('shared', $this->container($a)->getState());

		// restaurado o arquivo, o pacote pode ser aceito inteiro
		$ele->putContent('eletrica v1');
		$this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept'));
		$row = Server::get(PackageMapper::class)->find($pkg['id']);
		self::assertSame('accepted', $row->getStatus());
		self::assertNull($row->getError());
		self::assertSame(1, $this->container($a)->getPublishedRev());
		self::assertSame(1, $this->container($e)->getPublishedRev());
		self::assertSame('eletrica v1', $this->at('Obra/02_PUBLICADO/ELE/' . $this->cname('ELE', '0002') . '.ifc')?->getContent());
	}

	public function testBigPackagesAreAcceptedInTheBackgroundAndAreIdempotent(): void {
		// mais de ASYNC_ITEMS itens: vai para a fila sem depender de configuração (o cache de
		// configuração do Apache não é invalidado por escritas feitas pelo processo de teste)
		$ids = [];
		foreach (['ARQ', 'ELE'] as $team) {
			for ($i = 1; $i <= 3; $i++) {
				$ids[] = $this->shared($team, sprintf('%04d', count($ids) + 1), "conteudo $team $i");
			}
		}
		self::assertGreaterThan(PackageService::ASYNC_ITEMS, count($ids));
		$pkg = $this->authorized($ids);
		$queued = $this->ok($this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept'));
		self::assertSame('accepting', $queued['status'], 'foi para a fila');
		self::assertNull($this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc'));
		self::assertSame(409, $this->api('contratante1', 'POST', 'packages/' . $pkg['id'] . '/accept')->getStatusCode());
		$service = Server::get(PackageService::class);
		$service->process($pkg['id']);
		$service->process($pkg['id']); // de novo: nada muda
		self::assertSame('accepted', Server::get(PackageMapper::class)->find($pkg['id'])->getStatus());
		foreach ($ids as $id) {
			self::assertSame(1, $this->container($id)->getPublishedRev());
		}
		self::assertSame(1, $this->countRevisions($ids[0], 'accepted'));
	}

	public function testAResumedAcceptanceAfterTheFirstItemWasPlacedIsNeverSentBackToAuthorized(): void {
		$a = $this->shared('ARQ', '0001', 'planta v1');
		$e = $this->shared('ELE', '0002', 'eletrica v1');
		$pkg = $this->authorized([$a, $e]);
		// direto pelo serviço (a configuração do app fica em cache no Apache por alguns segundos)
		$config = Server::get(IAppConfig::class);
		$config->setValueInt('bimcde', 'review_async_bytes', 1);
		try {
			$queued = Server::get(PackageService::class)->accept($this->p, 'contratante1', $pkg['id']);
			self::assertSame('accepting', $queued->getStatus());
		} finally {
			$config->deleteKey('bimcde', 'review_async_bytes');
		}
		// o processo caiu com o primeiro item já no lugar em Publicado
		$first = $this->root()->get('Obra/02_PUBLICADO/ARQ');
		self::assertInstanceOf(Folder::class, $first);
		$first->newFile($this->cname('ARQ', '0001') . '.ifc', 'planta v1');
		$service = Server::get(PackageService::class);

		// o segundo item foi adulterado: a retomada não devolve o pacote a `authorized` (já há conteúdo publicado)
		$ele = $this->at('Obra/01_COMPARTILHADO/ELE/' . $this->cname('ELE', '0002') . '.ifc');
		self::assertNotNull($ele);
		$ele->putContent('adulterado');
		try {
			$service->process($pkg['id']);
			self::fail('a retomada deveria falhar');
		} catch (\OCA\BimCde\Exception\ProjectException) {
		}
		self::assertSame('accepting', Server::get(PackageMapper::class)->find($pkg['id'])->getStatus());
		self::assertSame(0, $this->container($a)->getPublishedRev());

		// quem aceitou deixou o papel e o arquivo foi restaurado: a retomada termina a publicação
		$ele->putContent('eletrica v1');
		$members = Server::get(\OCA\BimCde\Db\MemberMapper::class)->findActiveByProject($this->p->getId());
		$contractor = array_values(array_filter($members, static fn ($m) => $m->getPrincipalId() === 'contratante1'))[0];
		Server::get(MemberService::class)->end($contractor->getId(), 'test', 'saiu');
		$service->process($pkg['id']);
		self::assertSame('accepted', Server::get(PackageMapper::class)->find($pkg['id'])->getStatus());
		self::assertSame(1, $this->container($a)->getPublishedRev());
		self::assertSame(1, $this->container($e)->getPublishedRev());
		self::assertSame('planta v1', $this->at('Obra/02_PUBLICADO/ARQ/' . $this->cname('ARQ', '0001') . '.ifc')?->getContent());
		self::assertSame('eletrica v1', $this->at('Obra/02_PUBLICADO/ELE/' . $this->cname('ELE', '0002') . '.ifc')?->getContent());
	}

	private function countRevisions(int $containerId, string $decision): int {
		return count(array_filter(Server::get(ContainerRevisionMapper::class)->findByContainer($containerId), static fn ($r) => $r->getDecision() === $decision));
	}
}
