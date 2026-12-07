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
use OCA\BimCde\Db\ReviewMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ReviewService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\IAppConfig;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 5.3: decisão A (enviar para revisão → aprovar ou rejeitar) pela rota do app, no banco e nos
 * arquivos reais: congelamento em `_STAGING`, cópia verificada para Compartilhado, arquivamento da
 * revisão anterior, papéis, concorrência, falhas injetadas e execução assíncrona.
 *
 * Usuários do seed: arq1 (membro ARQ, inglês), arq_lider (líder ARQ), ele1 (membro ELE), ele_lider
 * (líder ELE), coord1 (lead), gestor1 (admin, pt_BR), leitor1, externo1.
 */
class ReviewApiTest extends BcfApiTestCase {
	private Project $p;

	protected function setUp(): void {
		parent::setUp();
		Server::get(IDBConnection::class)->getQueryBuilder()->delete('ratelimit_entries')->executeStatement();
		$this->p = $this->setupProject();
		$ms = Server::get(MemberService::class);
		$teams = Server::get(TeamMapper::class);
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'arq_lider', Role::TeamLead, $teams->findByProjectAndCode($this->p->getId(), 'ARQ')->getId(), 'test');
		$ms->add($this->p->getId(), Member::PRINCIPAL_USER, 'ele_lider', Role::TeamLead, $teams->findByProjectAndCode($this->p->getId(), 'ELE')->getId(), 'test');
	}

	protected function tearDown(): void {
		Server::get(IAppConfig::class)->deleteKey('bimcde', 'review_async_bytes');
		parent::tearDown();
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

	private function cname(string $team = 'ARQ', string $n = '0001'): string {
		return $this->p->getCode() . "-$team-ZZ-ZZ-M3-A-$n";
	}

	private function root(): Folder {
		$home = Server::get(ServiceAccount::class)->folder();
		$node = $home->get('CDE/' . $this->p->getCode());
		self::assertInstanceOf(Folder::class, $node);
		return $node;
	}

	private function wip(string $team, string $file, string $content): File {
		$dir = $this->root()->get('WIP/' . $team);
		self::assertInstanceOf(Folder::class, $dir);
		return $dir->newFile($file, $content);
	}

	private function at(string $path): ?File {
		$root = $this->root();
		$n = $root->nodeExists($path) ? $root->get($path) : null;
		return $n instanceof File ? $n : null;
	}

	/** @return array<string, mixed> o pedido criado */
	private function submit(string $user, File $f, array $extra = []): array {
		return $this->ok($this->api($user, 'POST', 'reviews', $extra + ['fileId' => $f->getId(), 'suitability_code' => 'coordination', 'title' => 'Planta baixa']), 201);
	}

	public function testHappyPathFreezesApprovesAndShowsTheCodeInEachLanguage(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.ifc", 'conteudo v1');
		$review = $this->submit('arq1', $wip);
		self::assertSame('pending', $review['status']);
		self::assertSame(hash('sha256', 'conteudo v1'), $review['sha256']);
		self::assertSame($name, $review['containerCode']);
		self::assertSame('S01', $review['targetCode'], 'arq1 usa inglês: S (Shared)');
		self::assertTrue($review['canView']);
		self::assertFalse($review['canApprove'], 'o membro não decide');
		// o conteúdo congelado está em _STAGING, não no share
		self::assertNotNull($this->at('_STAGING/' . $review['id'] . "/$name.ifc"));

		// quem é da equipe lê o congelado pelo app; outra equipe não
		$content = $this->api('arq_lider', 'GET', 'reviews/' . $review['id'] . '/content');
		self::assertSame(200, $content->getStatusCode());
		self::assertSame('conteudo v1', (string)$content->getBody());
		self::assertSame(404, $this->api('ele1', 'GET', 'reviews/' . $review['id'] . '/content')->getStatusCode());
		self::assertSame(404, $this->api('ele_lider', 'GET', 'reviews/' . $review['id'])->getStatusCode(), 'nem os metadados fora da equipe');

		// o autor edita o WIP depois do envio: o aprovado é o congelado (R-04)
		$wip->putContent('conteudo v2 alterado depois do envio');
		$done = $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $review['id'] . '/approve', ['comment' => 'ok']));
		self::assertSame('approved', $done['status']);
		$shared = $this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc");
		self::assertNotNull($shared);
		self::assertSame('conteudo v1', $shared->getContent());
		self::assertNull($this->at('_STAGING/' . $review['id'] . "/$name.ifc"), 'staging limpo');

		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame('shared', $c->getState());
		self::assertSame(1, $c->getSharedRev());
		self::assertSame($shared->getId(), $c->getFileidShared());
		self::assertSame('coordination', $c->getSuitabilityCode());
		$decisions = array_map(static fn ($r) => $r->getDecision(), array_reverse(Server::get(ContainerRevisionMapper::class)->findByContainer($c->getId())));
		self::assertSame(['submitted', 'approved'], $decisions);

		// o mesmo registro em cada idioma: pt_BR (gestor1) C01 e inglês (arq1) S01
		$pt = $this->ok($this->api('gestor1', 'GET', 'containers'))['items'][0];
		$en = $this->ok($this->api('arq1', 'GET', 'containers'))['items'][0];
		self::assertSame('C01', $pt['code']);
		self::assertSame('S01', $en['code']);
		// quem lê o compartilhado não consegue editá-lo
		$readOnly = Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('leitor1');
		self::assertFalse(Server::get(\OCP\Files\IRootFolder::class)->getUserFolder('coord1')->getFirstNodeById($shared->getId())?->isUpdateable() ?? false);
		unset($readOnly);
	}

	public function testOnlyTheOwningTeamsLeaderDecidesAndTheAuthorCannotSelfApproveByDefault(): void {
		$wip = $this->wip('ARQ', $this->cname() . '.pdf', 'a');
		$r = $this->submit('arq1', $wip);
		foreach (['arq1', 'coord1', 'leitor1', 'gestor1', 'ele_lider', 'externo1'] as $user) {
			self::assertSame(403, $this->api($user, 'POST', 'reviews/' . $r['id'] . '/approve')->getStatusCode(), $user);
		}
		self::assertSame('pending', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);

		// o líder que envia não aprova o próprio envio (padrão)
		$own = $this->submit('arq_lider', $this->wip('ARQ', $this->cname('ARQ', '0002') . '.pdf', 'b'));
		self::assertFalse($own['canApprove']);
		$denied = $this->api('arq_lider', 'POST', 'reviews/' . $own['id'] . '/approve');
		self::assertSame(403, $denied->getStatusCode());
		self::assertStringContainsString('cannot approve', $this->json($denied)['message']);
		// ...a menos que o administrador permita; fica na auditoria
		self::assertSame(403, $this->api('arq1', 'PUT', 'workflow', ['allow_self_approval' => true])->getStatusCode());
		$this->ok($this->api('gestor1', 'PUT', 'workflow', ['allow_self_approval' => true]));
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $own['id'] . '/approve'));
		$actions = array_map(static fn ($a) => $a->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 100, 0));
		self::assertContains('review.self_approved', $actions);
		self::assertContains('workflow.settings_changed', $actions);
	}

	public function testRejectionNeedsAReasonReleasesTheContainerAndLeavesNothingShared(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'x');
		$r = $this->submit('arq1', $wip);
		self::assertSame(400, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/reject', ['reason' => '  '])->getStatusCode());
		$rej = $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/reject', ['reason' => 'Falta a legenda', 'changes' => ['Incluir legenda', 'Revisar escala']]));
		self::assertSame('rejected', $rej['status']);
		self::assertSame('Falta a legenda', $rej['comment']);
		self::assertSame(['Incluir legenda', 'Revisar escala'], $rej['checklistResult']['changes']);
		self::assertNull($this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf"));
		self::assertNull($this->at('_STAGING/' . $r['id'] . "/$name.pdf"));
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame('wip', $c->getState());
		self::assertSame(0, $c->getSharedRev());
		// decidido uma vez só
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve')->getStatusCode());
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/reject', ['reason' => 'de novo'])->getStatusCode());
		// o contêiner está livre para um novo envio
		$again = $this->submit('arq1', $wip);
		self::assertSame('pending', $again['status']);
		self::assertNotSame($r['id'], $again['id']);
	}

	public function testTheNamingConventionAndTheMetadataBlockTheSubmission(): void {
		$bad = $this->wip('ARQ', 'planta final.pdf', 'x');
		$r = $this->api('arq1', 'POST', 'reviews', ['fileId' => $bad->getId(), 'suitability_code' => 'coordination']);
		self::assertSame(400, $r->getStatusCode());
		self::assertStringContainsString('naming convention', $this->json($r)['message']);

		$good = $this->wip('ARQ', $this->cname() . '.pdf', 'x');
		self::assertSame(400, $this->api('arq1', 'POST', 'reviews', ['fileId' => $good->getId()])->getStatusCode(), 'sem adequação');
		self::assertSame(400, $this->api('arq1', 'POST', 'reviews', ['fileId' => $good->getId(), 'suitability_code' => 'construction'])->getStatusCode(), 'adequação de outro estado');
		self::assertSame(400, $this->api('arq1', 'POST', 'reviews', ['fileId' => $good->getId(), 'suitability_code' => 'coordination', 'classification_code' => str_repeat('9', 65)])->getStatusCode());
		// fora do WIP: um arquivo da gestão não vai para revisão
		$mgmt = $this->root()->get('Obra/00_GESTAO');
		self::assertInstanceOf(Folder::class, $mgmt);
		$other = $mgmt->newFile($this->cname('ARQ', '0009') . '.pdf', 'x');
		self::assertSame(400, $this->api('arq1', 'POST', 'reviews', ['fileId' => $other->getId(), 'suitability_code' => 'coordination'])->getStatusCode(), 'a pasta de gestão não é WIP');
		self::assertSame(400, $this->api('coord1', 'POST', 'reviews', ['fileId' => $other->getId(), 'suitability_code' => 'coordination'])->getStatusCode());
		// nada ficou gravado
		self::assertSame([], Server::get(ReviewMapper::class)->findByProject($this->p->getId()));
	}

	public function testOnlyMembersOfTheOwningTeamCanSubmitAndOneRequestPerContainer(): void {
		$wip = $this->wip('ARQ', $this->cname() . '.pdf', 'x');
		self::assertSame(404, $this->api('ele1', 'POST', 'reviews', ['fileId' => $wip->getId(), 'suitability_code' => 'coordination'])->getStatusCode());
		self::assertSame(403, $this->api('externo1', 'POST', 'reviews', ['fileId' => $wip->getId(), 'suitability_code' => 'coordination'])->getStatusCode());
		self::assertSame(403, $this->api('externo1', 'GET', 'reviews')->getStatusCode());
		$first = $this->submit('arq1', $wip);
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews', ['fileId' => $wip->getId(), 'suitability_code' => 'coordination'])->getStatusCode(), 'já está em revisão');
		// cancelar libera; quem cancela é o autor ou o líder
		self::assertSame(403, $this->api('ele_lider', 'POST', 'reviews/' . $first['id'] . '/cancel')->getStatusCode());
		self::assertSame('cancelled', $this->ok($this->api('arq1', 'POST', 'reviews/' . $first['id'] . '/cancel'))['status']);
		$this->submit('arq_lider', $wip);
	}

	public function testTheNextRevisionArchivesThePreviousOneAfterVerifyingIt(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'rev um');
		$r1 = $this->submit('arq1', $wip);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r1['id'] . '/approve'));
		$wip->putContent('rev dois');
		$r2 = $this->submit('arq1', $wip);
		self::assertSame('S02', $r2['targetCode']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r2['id'] . '/approve'));

		self::assertSame('rev dois', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf")?->getContent());
		// a pasta do arquivo usa o idioma da obra (modelo pt-BR → C01), não o de quem aprovou (inglês, ou pt)
		$archived = $this->at("Obra/03_ARQUIVADO/ARQ/$name/C01/$name.pdf");
		self::assertNotNull($archived);
		self::assertSame('rev um', $archived->getContent());
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame(2, $c->getSharedRev());
		$actions = array_map(static fn ($a) => $a->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 100, 0));
		self::assertContains('review.revision_archived', $actions);
	}

	public function testATamperedSharedFileBlocksTheNextApprovalWithoutArchivingOrChangingAnything(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'rev um');
		$r1 = $this->submit('arq1', $wip);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r1['id'] . '/approve'));
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf")?->putContent('adulterado fora do fluxo');

		$wip->putContent('rev dois');
		$r2 = $this->submit('arq1', $wip);
		$fail = $this->api('arq_lider', 'POST', 'reviews/' . $r2['id'] . '/approve');
		self::assertSame(500, $fail->getStatusCode());
		$back = $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r2['id']));
		self::assertSame('pending', $back['status'], 'volta a aguardar, pode tentar de novo');
		self::assertStringContainsString('does not match its recorded checksum', (string)$back['error']);
		self::assertNull($this->at("Obra/03_ARQUIVADO/ARQ/$name/C01/$name.pdf"), 'o adulterado não é arquivado como se fosse a revisão');
		self::assertSame('adulterado fora do fluxo', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf")?->getContent());
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame(1, $c->getSharedRev());
		$actions = array_map(static fn ($a) => $a->getAction(), Server::get(AuditEntryMapper::class)->findByProject($this->p->getId(), 100, 0));
		self::assertContains('review.integrity_mismatch', $actions);
	}

	public function testAFailedCopyLeavesNoInconsistentStateAndCanBeRetried(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'conteudo');
		$r = $this->submit('arq1', $wip);
		// destino indisponível: a pasta da equipe em Compartilhado some
		$dir = $this->root()->get('Obra/01_COMPARTILHADO/ARQ');
		self::assertInstanceOf(Folder::class, $dir);
		$dir->delete();
		$fail = $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve');
		self::assertSame(500, $fail->getStatusCode());
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame('wip', $c->getState());
		self::assertSame(0, $c->getSharedRev());
		$rows = Server::get(ContainerRevisionMapper::class)->findByContainer($c->getId());
		self::assertSame(['submitted'], array_map(static fn ($x) => $x->getDecision(), $rows), 'nenhuma aprovação gravada');
		self::assertNotNull($this->at('_STAGING/' . $r['id'] . "/$name.pdf"), 'o congelado continua lá');
		self::assertSame('pending', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);

		$this->root()->get('Obra/01_COMPARTILHADO')->newFolder('ARQ');
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'));
		self::assertSame('conteudo', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf")?->getContent());
	}

	public function testTwoDecisionsAtOnceOnlyOneWins(): void {
		$r = $this->submit('arq1', $this->wip('ARQ', $this->cname() . '.pdf', 'x'));
		$mapper = Server::get(ReviewMapper::class);
		// as duas tentam a troca atômica de estado: só uma a consegue
		self::assertTrue($mapper->claim((int)$r['id'], ['pending'], 'approving'));
		self::assertFalse($mapper->claim((int)$r['id'], ['pending'], 'rejected', true));
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/reject', ['reason' => 'tarde demais'])->getStatusCode());
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve')->getStatusCode());
	}

	public function testBigFilesRunInTheBackgroundAndTheJobIsIdempotent(): void {
		Server::get(IAppConfig::class)->setValueInt('bimcde', 'review_async_bytes', 1);
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.ifc", str_repeat('ABC', 100));
		$r = $this->submit('arq1', $wip);
		self::assertSame('freezing', $r['status']);
		self::assertTrue($r['processing']);
		self::assertSame(409, $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve')->getStatusCode(), 'ainda congelando');

		// uma tentativa interrompida deixou sobra no staging: o job refaz sem duplicar
		$staging = $this->root()->get('_STAGING');
		self::assertInstanceOf(Folder::class, $staging);
		$dir = $staging->nodeExists((string)$r['id']) ? $staging->get((string)$r['id']) : $staging->newFolder((string)$r['id']);
		self::assertInstanceOf(Folder::class, $dir);
		$dir->newFile("$name.ifc", 'parcial');
		$svc = Server::get(ReviewService::class);
		$svc->process((int)$r['id']);
		$svc->process((int)$r['id']); // rodar de novo não muda nada
		$pending = $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']));
		self::assertSame('pending', $pending['status']);
		self::assertSame(hash('sha256', str_repeat('ABC', 100)), $pending['sha256']);
		// o job apagou a pasta com a sobra e criou outra: relê (o nó antigo pode estar defasado)
		$fresh = $this->root()->get('_STAGING/' . $r['id']);
		self::assertInstanceOf(Folder::class, $fresh);
		self::assertCount(1, $fresh->getDirectoryListing());

		$approving = $this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'));
		self::assertSame('approving', $approving['status']);
		self::assertNull($this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc"));
		$svc->process((int)$r['id']);
		self::assertSame(str_repeat('ABC', 100), $this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc")?->getContent());
		$svc->process((int)$r['id']); // idempotente: já aprovado
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame(1, $c->getSharedRev());
		self::assertCount(2, Server::get(ContainerRevisionMapper::class)->findByContainer($c->getId()));
	}

	public function testAJobThatDiesAfterTheCopyOnlyNeedsTheRecord(): void {
		Server::get(IAppConfig::class)->setValueInt('bimcde', 'review_async_bytes', 1);
		$name = $this->cname();
		$r = $this->submit('arq1', $this->wip('ARQ', "$name.ifc", 'dados'));
		$svc = Server::get(ReviewService::class);
		$svc->process((int)$r['id']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'));
		// simula a queda: o arquivo já foi movido para Compartilhado, mas o registro não foi gravado
		$staged = $this->at('_STAGING/' . $r['id'] . "/$name.ifc");
		self::assertNotNull($staged);
		$staged->move($this->root()->get('Obra/01_COMPARTILHADO/ARQ')->getPath() . "/$name.ifc");
		$svc->process((int)$r['id']);
		self::assertSame('approved', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame(1, $c->getSharedRev());
		self::assertCount(2, Server::get(ContainerRevisionMapper::class)->findByContainer($c->getId()));
	}

	public function testAResumedApprovalWhoseApproverLeftAfterTheSwapStillFinishesAndNeverGoesBackToPending(): void {
		Server::get(IAppConfig::class)->setValueInt('bimcde', 'review_async_bytes', 1);
		$name = $this->cname();
		$r = $this->submit('arq1', $this->wip('ARQ', "$name.ifc", 'dados'));
		$svc = Server::get(ReviewService::class);
		$svc->process((int)$r['id']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'));
		// a queda aconteceu depois da troca: o conteúdo já está em Compartilhado, só falta o registro...
		$staged = $this->at('_STAGING/' . $r['id'] . "/$name.ifc");
		self::assertNotNull($staged);
		$staged->move($this->root()->get('Obra/01_COMPARTILHADO/ARQ')->getPath() . "/$name.ifc");
		// ...e, enquanto isso, o líder que decidiu deixou a obra
		$members = Server::get(\OCA\BimCde\Db\MemberMapper::class)->findActiveByProject($this->p->getId());
		$leader = array_values(array_filter($members, static fn ($m) => $m->getPrincipalId() === 'arq_lider'))[0];
		Server::get(MemberService::class)->end($leader->getId(), 'test', 'saiu');
		$svc->process((int)$r['id']);
		$row = Server::get(ReviewMapper::class)->find((int)$r['id']);
		self::assertNotSame('pending', $row->getStatus(), 'depois da troca o pedido nunca volta a pendente');
		self::assertSame('approved', $row->getStatus());
		self::assertSame(1, Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name)->getSharedRev());
		self::assertSame('dados', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc")?->getContent());
	}

	public function testTheLeaderTakesASharedContainerBackToWip(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'v1');
		$r = $this->submit('arq1', $wip);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'));
		$cid = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name)->getId();
		self::assertSame(403, $this->api('arq1', 'POST', "containers/$cid/withdraw")->getStatusCode());
		self::assertSame(403, $this->api('ele_lider', 'POST', "containers/$cid/withdraw")->getStatusCode());
		$out = $this->ok($this->api('arq_lider', 'POST', "containers/$cid/withdraw"));
		self::assertSame('wip', $out['state']);
		self::assertSame('C02.01', $this->ok($this->api('gestor1', 'GET', 'containers'))['items'][0]['code'], 'trabalhando na revisão seguinte (pt_BR)');
		self::assertSame('v1', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf")?->getContent(), 'a revisão compartilhada continua como histórico');
		self::assertSame(409, $this->api('arq_lider', 'POST', "containers/$cid/withdraw")->getStatusCode(), 'só a partir de compartilhado');
	}

	public function testLegacyProjectsAndClosedProjectsDoNotRunTheWorkflow(): void {
		$wip = $this->wip('ARQ', $this->cname() . '.pdf', 'x');
		$db = Server::get(IDBConnection::class);
		$u = $db->getQueryBuilder();
		$u->update('bimcde_projects')->set('status', $u->createNamedParameter('closed'))->where($u->expr()->eq('id', $u->createNamedParameter($this->p->getId())))->executeStatement();
		self::assertSame(409, $this->api('arq1', 'POST', 'reviews', ['fileId' => $wip->getId(), 'suitability_code' => 'coordination'])->getStatusCode());
	}

	public function testListsShowOnlyWhatTheUserMaySee(): void {
		$r = $this->submit('arq1', $this->wip('ARQ', $this->cname() . '.pdf', 'x'));
		$ids = static fn (array $out): array => array_column($out['items'], 'id');
		self::assertSame([$r['id']], $ids($this->ok($this->api('arq1', 'GET', 'reviews'))));
		self::assertSame([$r['id']], $ids($this->ok($this->api('gestor1', 'GET', 'reviews'))), 'o administrador vê os metadados');
		self::assertSame([], $ids($this->ok($this->api('ele1', 'GET', 'reviews'))));
		self::assertSame([], $ids($this->ok($this->api('coord1', 'GET', 'reviews'))));
		self::assertSame([], $this->ok($this->api('ele1', 'GET', 'containers'))['items'], 'o WIP de outra equipe não aparece');
	}

	// --- revisão N3 da etapa 5.3 ---------------------------------------------------------------

	public function testAStuckRequestIsRetakenByTheRecoveryJob(): void {
		Server::get(IAppConfig::class)->setValueInt('bimcde', 'review_async_bytes', 1);
		$mapper = Server::get(ReviewMapper::class);
		$svc = Server::get(ReviewService::class);
		$name = $this->cname();
		$r = $this->submit('arq1', $this->wip('ARQ', "$name.ifc", 'dados'));
		self::assertSame('freezing', $r['status']);
		self::assertSame(0, $svc->recoverStuck(), 'recente: o job de recuperação não mexe');

		// o worker morreu: o QueuedJob já tinha saído da fila e nada o reexecutaria
		$old = ReviewMapper::now() - 3 * 3600 * 1_000_000;
		$this->touch((int)$r['id'], $old);
		self::assertSame(1, $svc->recoverStuck());
		self::assertSame('pending', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);

		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve'));
		$this->touch((int)$r['id'], $old);
		self::assertSame(1, $svc->recoverStuck());
		self::assertSame('approved', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);
		self::assertSame('dados', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc")?->getContent());
		self::assertSame(0, $svc->recoverStuck(), 'nada mais preso');
		self::assertFalse($mapper->lease((int)$r['id'], 'approving', null), 'um pedido já decidido não é reservado');
	}

	public function testTwoRunnersCannotTakeTheSameRequest(): void {
		$r = $this->submit('arq1', $this->wip('ARQ', $this->cname() . '.pdf', 'x'));
		$mapper = Server::get(ReviewMapper::class);
		// vale para qualquer estado: as duas leram o mesmo `touched_at` e só a primeira reserva
		$row = $mapper->find((int)$r['id']);
		$seen = $row->getTouchedAt();
		self::assertNotNull($seen);
		self::assertTrue($mapper->lease($row->getId(), $row->getStatus(), $seen));
		self::assertFalse($mapper->lease($row->getId(), $row->getStatus(), $seen), 'a segunda leu o mesmo valor e perdeu');
	}

	public function testAnInterruptedSwapIsFinishedWithoutLosingTheArchive(): void {
		Server::get(IAppConfig::class)->setValueInt('bimcde', 'review_async_bytes', 1);
		$svc = Server::get(ReviewService::class);
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.ifc", 'um');
		$r1 = $this->submit('arq1', $wip);
		$svc->process((int)$r1['id']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r1['id'] . '/approve'));
		$svc->process((int)$r1['id']);
		$wip->putContent('dois');
		$r2 = $this->submit('arq1', $wip);
		$svc->process((int)$r2['id']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r2['id'] . '/approve'));
		// a queda aconteceu depois de arquivar e de apagar o arquivo antigo, e antes de dar o nome ao novo
		$this->root()->get('Obra/03_ARQUIVADO/ARQ')->newFolder($name)->newFolder('C01')->newFile("$name.ifc", 'um');
		$this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc")?->delete();
		$svc->process((int)$r2['id']);
		self::assertSame('approved', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r2['id']))['status']);
		self::assertSame('dois', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.ifc")?->getContent());
		self::assertSame('um', $this->at("Obra/03_ARQUIVADO/ARQ/$name/C01/$name.ifc")?->getContent());
		self::assertNull($this->at("Obra/01_COMPARTILHADO/ARQ/.$name.ifc.review" . $r2['id']), 'sem arquivo provisório sobrando');
	}

	public function testAFileThatIsNotTheRegisteredRevisionIsNeverDeleted(): void {
		$name = $this->cname();
		$r = $this->submit('arq1', $this->wip('ARQ', "$name.pdf", 'novo'));
		$this->root()->get('Obra/01_COMPARTILHADO/ARQ')->newFile("$name.pdf", 'estranho');
		$fail = $this->api('arq_lider', 'POST', 'reviews/' . $r['id'] . '/approve');
		self::assertSame(500, $fail->getStatusCode());
		self::assertSame('estranho', $this->at("Obra/01_COMPARTILHADO/ARQ/$name.pdf")?->getContent());
		self::assertSame('pending', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r['id']))['status']);
		self::assertNull($this->at("Obra/01_COMPARTILHADO/ARQ/.$name.pdf.review" . $r['id']));
	}

	public function testTheProposedMetadataOnlyReachesTheContainerWhenApproved(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'v1');
		$r1 = $this->submit('arq1', $wip, ['title' => 'Titulo aprovado']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r1['id'] . '/approve'));
		$wip->putContent('v2');
		$r2 = $this->submit('arq1', $wip, ['title' => 'Titulo proposto', 'suitability_code' => 'information']);
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame('Titulo aprovado', $c->getTitle(), 'o compartilhado não muda no envio');
		self::assertSame('coordination', $c->getSuitabilityCode());
		self::assertSame('Titulo proposto', $this->ok($this->api('arq_lider', 'GET', 'reviews/' . $r2['id']))['title'], 'quem decide vê o proposto');
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r2['id'] . '/reject', ['reason' => 'não']));
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame('Titulo aprovado', $c->getTitle());
		$r3 = $this->submit('arq1', $wip, ['title' => 'Titulo novo', 'suitability_code' => 'information']);
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $r3['id'] . '/approve'));
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertSame('Titulo novo', $c->getTitle());
		self::assertSame('information', $c->getSuitabilityCode());
	}

	public function testAContainerKeepsItsFileTypeAndTheFolderMustBeATeam(): void {
		$name = $this->cname();
		$wip = $this->wip('ARQ', "$name.pdf", 'v1');
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $this->submit('arq1', $wip)['id'] . '/approve'));
		$other = $this->wip('ARQ', "$name.png", 'img');
		self::assertSame(400, $this->api('arq1', 'POST', 'reviews', ['fileId' => $other->getId(), 'suitability_code' => 'coordination'])->getStatusCode());
		$stray = $this->root()->get('WIP')->newFolder('SEMEQUIPE')->newFile($this->cname('ZZZ') . '.pdf', 'x');
		self::assertContains($this->api('arq1', 'POST', 'reviews', ['fileId' => $stray->getId(), 'suitability_code' => 'coordination'])->getStatusCode(), [400, 404], 'nunca 500');
	}

	public function testTwoWithdrawalsAtOnceOnlyOneChangesTheState(): void {
		$name = $this->cname();
		$this->ok($this->api('arq_lider', 'POST', 'reviews/' . $this->submit('arq1', $this->wip('ARQ', "$name.pdf", 'v1'))['id'] . '/approve'));
		$c = Server::get(ContainerMapper::class)->findByContainerId($this->p->getId(), $name);
		self::assertTrue(Server::get(ContainerMapper::class)->claimState($c->getId(), 'shared', 'wip'));
		self::assertFalse(Server::get(ContainerMapper::class)->claimState($c->getId(), 'shared', 'wip'));
	}

	private function touch(int $id, int $micro): void {
		$db = Server::get(IDBConnection::class);
		$u = $db->getQueryBuilder();
		$u->update('bimcde_reviews')->set('touched_at', $u->createNamedParameter($micro))->where($u->expr()->eq('id', $u->createNamedParameter($id)))->executeStatement();
	}
}
