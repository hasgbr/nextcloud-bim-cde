<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\BackgroundJob\DueDatesJob;
use OCA\BimCde\Service\Bcf\TopicService;
use OCA\BimCde\Service\DueDateService;
use OCP\App\IAppManager;
use OCP\BackgroundJob\IJobList;
use OCP\IDBConnection;
use OCP\Notification\IManager;
use OCP\Server;

/**
 * Etapa 4.4: o job diário avisa prazos (D-3, hoje, vencido) uma vez por prazo e o widget do painel lista
 * os apontamentos abertos do usuário, os mais urgentes primeiro, só os que ele pode ver.
 */
class BcfDueDatesTest extends BcfApiTestCase {
	private const USERS = ['gestor1', 'coord1', 'arq1', 'ele1', 'leitor1', 'contratante1'];

	protected function setUp(): void {
		// na CLI do phpunit estes apps não vêm carregados (na web o Nextcloud os carrega)
		$apps = Server::get(IAppManager::class);
		$apps->loadApp('notifications');
		$apps->loadApp('activity');
		$this->clean();
	}

	protected function tearDown(): void {
		$this->clean();
		$db = Server::get(IDBConnection::class);
		$q = $db->getQueryBuilder();
		$q->delete('bimcde_due_notices')->executeStatement();
		parent::tearDown();
	}

	private function clean(): void {
		$m = Server::get(IManager::class);
		foreach (self::USERS as $uid) {
			$n = $m->createNotification();
			$n->setApp('bimcde')->setUser($uid);
			$m->markProcessed($n);
		}
		$db = Server::get(IDBConnection::class);
		$q = $db->getQueryBuilder();
		$q->delete('activity')->where($q->expr()->eq('app', $q->createNamedParameter('bimcde')))->executeStatement();
	}

	/** @return list<string> assuntos do sino do usuário, no idioma dele */
	private function bell(string $uid): array {
		$r = $this->ocs($uid, 'GET', 'apps/notifications/api/v2/notifications');
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		$data = json_decode((string)$r->getBody(), true)['ocs']['data'] ?? [];
		return array_values(array_map(static fn (array $n) => (string)$n['subject'], array_filter($data, static fn (array $n) => ($n['app'] ?? '') === 'bimcde')));
	}

	private function day(int $offset): string {
		return gmdate('Y-m-d\T12:00:00\Z', time() + $offset * 86400);
	}

	private function runJob(): void {
		Server::get(DueDatesJob::class)->start(Server::get(IJobList::class));
	}

	public function testTheDailyJobWarnsOncePerDueDate(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$mk = fn (string $title, ?string $to, int $days) => $topics->create($p, 'coord1', ['title' => $title, 'topic_type' => 'request', 'assigned_to' => $to, 'due_date' => $this->day($days)]);
		$soon = $mk('Entregar planta', 'ele1', 3);
		$today = $mk('Responder RFI', 'arq1', 0);
		$late = $mk('Revisar memorial', 'ele1', -2);
		$far = $mk('Longe', 'ele1', 10);
		$done = $mk('Já resolvido', 'ele1', -5);
		$topics->update($p, 'coord1', $done['guid'], ['topic_status' => 'resolved']);
		$mk('Sem responsável', null, 0);
		$this->clean();

		$this->runJob();

		$ele = $this->bell('ele1');
		$this->assertCount(2, $ele, 'D-3 e vencido; o longe, o resolvido e o dos outros não');
		$text = implode(' | ', $ele);
		$this->assertStringContainsString('Entregar planta', $text);
		$this->assertStringContainsString('vence em 3 dias', $text);
		$this->assertStringContainsString('Revisar memorial', $text);
		$this->assertStringContainsString('venceu em', $text);
		$this->assertStringNotContainsString('Longe', $text);
		$this->assertStringNotContainsString('Já resolvido', $text);
		// arq1 (en) é avisado do que vence hoje, em inglês
		$arq = $this->bell('arq1');
		$this->assertCount(1, $arq);
		$this->assertStringContainsString('is due today', $arq[0]);
		$this->assertSame([], $this->bell('coord1'), 'quem criou, sem ser o responsável, nada recebe');
		$this->assertSame([], $this->bell('leitor1'));

		// o aviso também vai para o fluxo do Activity (e entra na fila de e-mail por padrão)
		$r = $this->ocs('ele1', 'GET', 'apps/activity/api/v2/activity/all', ['limit' => 50]);
		$acts = array_filter(json_decode((string)$r->getBody(), true)['ocs']['data'] ?? [], static fn (array $a) => ($a['app'] ?? '') === 'bimcde' && ($a['type'] ?? '') === 'bimcde_due');
		$this->assertCount(2, $acts);

		// idempotente: rodar de novo, no mesmo dia, não repete nada
		$this->runJob();
		$this->assertSame(0, Server::get(DueDateService::class)->run());
		$this->assertCount(2, $this->bell('ele1'));
		$this->assertCount(1, $this->bell('arq1'));

		// no dia seguinte (instante simulado): o D-3 não se repete e o que vencia hoje passa a vencido (um aviso novo)
		$this->assertSame(1, Server::get(DueDateService::class)->run(time() + 86400));
		$this->assertCount(2, $this->bell('ele1'));
		$arq = $this->bell('arq1');
		$this->assertCount(2, $arq);
		$this->assertStringContainsString('was due on', $arq[0]);
		$this->assertSame(0, Server::get(DueDateService::class)->run(time() + 2 * 86400), 'vencido avisa uma vez só');

		// mudar o prazo rearma o aviso
		$topics->update($p, 'coord1', $soon['guid'], ['due_date' => $this->day(1)]);
		$this->assertSame(1, Server::get(DueDateService::class)->run());
		$this->assertCount(3, $this->bell('ele1'));
		$this->assertNotSame('', $today['guid'] . $late['guid'] . $far['guid']);
	}

	public function testTheJobRunByOccTwiceNotifiesOnce(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$topics->create($p, 'coord1', ['title' => 'Prazo amanhã', 'topic_type' => 'request', 'assigned_to' => 'ele1', 'due_date' => $this->day(1)]);
		$this->clean();

		$id = null;
		foreach (Server::get(IJobList::class)->getJobsIterator(DueDatesJob::class, null, 0) as $job) {
			$id = $job->getId();
		}
		$this->assertNotNull($id, 'o job diário está registrado');
		foreach ([1, 2] as $run) {
			exec('php /var/www/nextcloud/occ background-job:execute ' . (int)$id . ' --force-execute 2>&1', $out, $code);
			$this->assertSame(0, $code, "execução $run: " . implode("\n", $out));
		}
		$bell = $this->bell('ele1');
		$this->assertCount(1, $bell);
		$this->assertStringContainsString('vence em 1 dia', $bell[0]);
	}

	public function testFormerMembersAndClosedProjectsAreNotWarned(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$topics->create($p, 'coord1', ['title' => 'Prazo hoje', 'topic_type' => 'request', 'assigned_to' => 'ele1', 'due_date' => $this->day(0)]);
		$this->endParticipation($p->getId(), 'ele1');
		$this->clean();
		Server::get(DueDateService::class)->run();
		$this->assertSame([], $this->bell('ele1'), 'quem saiu da obra não recebe');

		// obra encerrada: ninguém é avisado
		$q = $p2 = $this->setupProject();
		$topics->create($p2, 'coord1', ['title' => 'Obra encerrada', 'topic_type' => 'request', 'assigned_to' => 'arq1', 'due_date' => $this->day(0)]);
		$db = Server::get(IDBConnection::class);
		$u = $db->getQueryBuilder();
		$u->update('bimcde_projects')->set('status', $u->createNamedParameter('closed'))->where($u->expr()->eq('id', $u->createNamedParameter($q->getId())))->executeStatement();
		$this->clean();
		Server::get(DueDateService::class)->run();
		$this->assertSame([], $this->bell('arq1'));
	}

	public function testOldOverdueIssuesDoNotTriggerABurstAndReassigningStartsOver(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$topics->create($p, 'coord1', ['title' => 'Atraso antigo', 'topic_type' => 'request', 'assigned_to' => 'ele1', 'due_date' => $this->day(-30)]);
		$t = $topics->create($p, 'coord1', ['title' => 'Prazo em 2 dias', 'topic_type' => 'request', 'assigned_to' => 'ele1', 'due_date' => $this->day(2)]);
		$this->clean();
		$this->assertSame(1, Server::get(DueDateService::class)->run(), 'só o de 2 dias; o atraso de 30 dias fica fora');
		$this->assertCount(1, $this->bell('ele1'));
		// reatribuído, o novo responsável recebe o mesmo aviso (a chave dos avisos não inclui a pessoa)
		$topics->update($p, 'coord1', $t['guid'], ['assigned_to' => 'arq1']);
		$this->assertSame(1, Server::get(DueDateService::class)->run());
		$arq = array_values(array_filter($this->bell('arq1'), static fn (string $s) => str_contains($s, 'is due in 2 days')));
		$this->assertCount(1, $arq);
	}

	public function testANoticeAlreadyDeliveredDisappearsWhenTheAccessIsLost(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$topics->create($p, 'coord1', ['title' => 'Título sigiloso', 'topic_type' => 'request', 'assigned_to' => 'ele1', 'due_date' => $this->day(0)]);
		$this->clean();
		Server::get(DueDateService::class)->run();
		$this->assertCount(1, $this->bell('ele1'));
		$r = $this->ocs('ele1', 'GET', 'apps/activity/api/v2/activity/all', ['limit' => 50]);
		$mine = fn () => array_filter(json_decode((string)$this->ocs('ele1', 'GET', 'apps/activity/api/v2/activity/all', ['limit' => 50])->getBody(), true)['ocs']['data'] ?? [], static fn (array $a) => ($a['app'] ?? '') === 'bimcde');
		$this->assertSame(200, $r->getStatusCode());
		$this->assertNotEmpty($mine());

		$this->endParticipation($p->getId(), 'ele1');
		// sobra só o aviso de que a participação terminou (sem título de apontamento)
		$bell = $this->bell('ele1');
		$this->assertStringNotContainsString('Título sigiloso', implode(' | ', $bell), 'o título gravado no sino não aparece mais para quem perdeu o acesso');
		$this->assertCount(1, $bell);
		$this->assertStringContainsString('encerrou a sua participação', $bell[0]);
		$subjects = implode(' | ', array_map(static fn (array $a) => (string)$a['subject'], $mine()));
		$this->assertStringNotContainsString('Título sigiloso', $subjects, 'nem no fluxo do Activity');
		$this->assertStringContainsString('encerrou a sua participação', $subjects);
	}

	private function endParticipation(int $projectId, string $uid): void {
		$ms = Server::get(\OCA\BimCde\Service\MemberService::class);
		foreach (Server::get(\OCA\BimCde\Db\MemberMapper::class)->findActiveByProject($projectId) as $m) {
			if ($m->getPrincipalId() === $uid) {
				$ms->end($m->getId(), 'gestor1', 'fim');
			}
		}
	}

	public function testTheDashboardWidgetListsMyOpenIssuesMostUrgentFirst(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$mk = fn (string $title, string $to, ?int $days) => $topics->create($p, 'coord1', ['title' => $title, 'topic_type' => 'request', 'assigned_to' => $to] + ($days === null ? [] : ['due_date' => $this->day($days)]));
		$mk('Sem prazo', 'ele1', null);
		$mk('Daqui a dois dias', 'ele1', 2);
		$mk('Vencido faz tempo', 'ele1', -4);
		$mk('De outra pessoa', 'arq1', 1);
		$closed = $mk('Fechado', 'ele1', -1);
		$topics->update($p, 'coord1', $closed['guid'], ['topic_status' => 'closed']);

		$r = $this->ocs('ele1', 'GET', 'apps/dashboard/api/v2/widget-items', ['widgets' => ['bimcde_issues'], 'limit' => 30]);
		$this->assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		$items = json_decode((string)$r->getBody(), true)['ocs']['data']['bimcde_issues']['items'] ?? [];
		$mine = array_values(array_filter($items, static fn (array $i) => str_contains((string)$i['subtitle'], $p->getCode())));
		$this->assertSame(
			['Vencido faz tempo', 'Daqui a dois dias', 'Sem prazo'],
			array_map(static fn (array $i) => preg_replace('/^\S+ /', '', (string)$i['title']), $mine),
		);
		$this->assertStringContainsString('Vencido há 4 dias', (string)$mine[0]['subtitle']);
		$this->assertStringContainsString('Vence em 2 dias', (string)$mine[1]['subtitle']);
		$this->assertStringContainsString('Aberto', (string)$mine[2]['subtitle']);
		$this->assertStringContainsString('#/projects/' . $p->getId() . '/issues/', (string)$mine[0]['link']);

		// quem saiu da obra deixa de ver os apontamentos que ainda estão atribuídos a ele
		$this->endParticipation($p->getId(), 'ele1');
		$r = $this->ocs('ele1', 'GET', 'apps/dashboard/api/v2/widget-items', ['widgets' => ['bimcde_issues'], 'limit' => 30]);
		$this->assertSame([], array_values(array_filter(json_decode((string)$r->getBody(), true)['ocs']['data']['bimcde_issues']['items'] ?? [], static fn (array $i) => str_contains((string)$i['subtitle'], $p->getCode()))));
		$r = $this->ocs('leitor1', 'GET', 'apps/dashboard/api/v2/widget-items', ['widgets' => ['bimcde_issues']]);
		$this->assertSame([], array_values(array_filter(json_decode((string)$r->getBody(), true)['ocs']['data']['bimcde_issues']['items'] ?? [], static fn (array $i) => str_contains((string)$i['subtitle'], $p->getCode()))));
	}
}
