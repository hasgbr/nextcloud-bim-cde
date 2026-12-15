<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Event\ContainerRejected;
use OCA\BimCde\Event\PackageAuthorized;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\Bcf\CommentService;
use OCA\BimCde\Service\Bcf\TopicService;
use OCA\BimCde\Service\MemberService;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Notification\IManager;
use OCP\Server;

/**
 * Etapa 4.2: os eventos viram notificações do sino de verdade, lidas pela API do app Notifications
 * como cada destinatário, no idioma dele (ele1 e coord1 em pt_BR; arq1 e contratante1 em en).
 */
class BcfNotificationsTest extends BcfApiTestCase {
	private const USERS = ['gestor1', 'coord1', 'arq1', 'ele1', 'leitor1', 'contratante1'];

	protected function setUp(): void {
		// nesta CLI o app Notifications não vem carregado (na web o Nextcloud o carrega), e sem ele `notify()` não grava nada
		Server::get(\OCP\App\IAppManager::class)->loadApp('notifications');
		$this->clean();
	}

	protected function tearDown(): void {
		$this->clean();
		parent::tearDown();
	}

	private function clean(): void {
		$m = Server::get(IManager::class);
		foreach (self::USERS as $uid) {
			$n = $m->createNotification();
			$n->setApp('bimcde')->setUser($uid);
			$m->markProcessed($n);
		}
	}

	/** @return list<array<string, mixed>> as notificações do app, mais novas primeiro */
	private function bell(string $uid): array {
		$r = $this->ocs($uid, 'GET', 'apps/notifications/api/v2/notifications');
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		$data = json_decode((string)$r->getBody(), true)['ocs']['data'] ?? [];
		return array_values(array_filter($data, static fn (array $n) => ($n['app'] ?? '') === 'bimcde'));
	}

	/** @return list<string> */
	private function subjects(string $uid): array {
		return array_map(static fn (array $n) => (string)$n['subject'], $this->bell($uid));
	}

	public function testAssignmentReachesTheAssigneeInHisLanguage(): void {
		$p = $this->setupProject();
		$this->clean();
		$topics = Server::get(TopicService::class);
		$t = $topics->create($p, 'arq1', ['title' => 'Colisão no eixo B', 'topic_type' => 'clash', 'assigned_to' => 'ele1']);

		$bell = $this->bell('ele1');
		$this->assertCount(1, $bell);
		$this->assertStringContainsString('atribuiu a você o apontamento ' . $p->getCode() . '-0001 Colisão no eixo B', (string)$bell[0]['subject']);
		$this->assertStringContainsString('#/projects/' . $p->getId() . '/issues/' . $t['guid'], (string)$bell[0]['link']);
		$this->assertSame([], $this->bell('arq1'), 'o autor da atribuição não recebe nada');
		$this->assertSame([], $this->bell('leitor1'));

		// o coordenador (lead) é avisado da criação; o responsável, só da atribuição
		$this->assertCount(1, $this->bell('coord1'));
		$this->assertStringContainsString('criou o apontamento', (string)$this->bell('coord1')[0]['subject']);
	}

	public function testStatusCommentAndMentionAcrossLanguages(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$comments = Server::get(CommentService::class);
		$t = $topics->create($p, 'arq1', ['title' => 'Pergunta', 'topic_type' => 'question', 'assigned_to' => 'ele1']);
		$this->clean();

		// responsável (pt_BR) resolve: o autor (en) é avisado em inglês
		$topics->update($p, 'ele1', $t['guid'], ['topic_status' => 'resolved']);
		$arq = $this->bell('arq1');
		$this->assertCount(1, $arq);
		$this->assertStringContainsString('changed the status of', (string)$arq[0]['subject']);
		$this->assertStringContainsString('to Resolved', (string)$arq[0]['subject']);

		// comentário com menção ao responsável: ele recebe só a menção, em português; o autor do apontamento (en) recebe o comentário
		$this->clean();
		$comments->create($p, 'coord1', $t['guid'], ['comment' => 'Veja isto @ele1']);
		$ele = $this->subjects('ele1');
		$this->assertCount(1, $ele, 'menção substitui o aviso de comentário');
		$this->assertStringContainsString('mencionou você em', $ele[0]);
		$arq = $this->subjects('arq1');
		$this->assertCount(1, $arq);
		$this->assertStringContainsString('commented on', $arq[0]);
		$this->assertSame([], $this->bell('coord1'), 'quem comenta não é avisado de si mesmo');
	}

	public function testMembershipAndPhase5EventsRenderInBothLanguages(): void {
		$p = $this->setupProject();
		$this->clean();
		$ms = Server::get(MemberService::class);
		$m = $ms->add($p->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Appointing, null, 'gestor1');
		$this->assertStringContainsString('added you to the project ' . $p->getCode() . ' as Appointing party', $this->subjects('contratante1')[0]);
		$ms->end($m->getId(), 'gestor1', 'fim do contrato');
		$subjects = $this->subjects('contratante1');
		$this->assertCount(2, $subjects);
		$this->assertTrue(count(array_filter($subjects, static fn (string $x) => str_contains($x, 'ended your participation in the project ' . $p->getCode()))) === 1);

		// eventos da fase 5 (ainda sem serviço): despachados à mão
		$d = Server::get(IEventDispatcher::class);
		$d->dispatchTyped(new ContainerRejected($p->getId(), $p->getCode(), 'gestor1', 9, 'X-ELE-001', null, 1, 'ele1', 'faltou a legenda'));
		$rej = $this->bell('ele1');
		$this->assertCount(1, $rej);
		$this->assertStringContainsString('rejeitou X-ELE-001 em ' . $p->getCode(), (string)$rej[0]['subject']);
		$this->assertStringContainsString('Motivo: faltou a legenda', (string)$rej[0]['message']);

		$this->clean();
		$ms->add($p->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Appointing, null, 'gestor1');
		$this->clean();
		$d->dispatchTyped(new PackageAuthorized($p->getId(), $p->getCode(), 'coord1', 4, 'Entrega 1'));
		$this->assertStringContainsString('authorized the package Entrega 1', $this->subjects('contratante1')[0]);
	}

	public function testReaderNeverGetsIssueNotificationsAndLeavingEndsThem(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$t = $topics->create($p, 'arq1', ['title' => 'Segredo', 'topic_type' => 'comment', 'assigned_to' => 'ele1']);
		$this->clean();
		$comments = Server::get(CommentService::class);
		$comments->create($p, 'arq1', $t['guid'], ['comment' => 'oi @leitor1']);
		$this->assertSame([], $this->bell('leitor1'));

		// quem saiu da obra deixa de receber títulos de apontamentos
		$ms = Server::get(MemberService::class);
		foreach (Server::get(\OCA\BimCde\Db\MemberMapper::class)->findActiveByProject($p->getId()) as $row) {
			if ($row->getPrincipalId() === 'ele1') {
				$ms->end($row->getId(), 'gestor1', 'fim do contrato');
			}
		}
		$this->clean();
		$topics->update($p, 'coord1', $t['guid'], ['topic_status' => 'closed']);
		$this->assertSame([], $this->bell('ele1'));
		$this->assertCount(1, $this->bell('arq1'), 'o autor, que continua na obra, é avisado');
	}
}
