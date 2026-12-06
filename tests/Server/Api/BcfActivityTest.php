<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Api;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\Bcf\CommentService;
use OCA\BimCde\Service\Bcf\TopicService;
use OCA\BimCde\Service\MemberService;
use OCP\App\IAppManager;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;

/**
 * Etapa 4.3: os eventos aparecem no fluxo do app Activity (API do Activity, como cada destinatário, no
 * idioma dele) e entram na fila de e-mail conforme a escolha do usuário; com um receptor SMTP de teste
 * em 127.0.0.1:1025 (`dev/tools/smtp-sink.py`) o digest é enviado e lido de verdade.
 */
class BcfActivityTest extends BcfApiTestCase {
	private const USERS = ['gestor1', 'coord1', 'arq1', 'ele1', 'leitor1', 'contratante1'];
	private const MAIL_DIR = '/opt/bimcde-dev/mail';

	protected function setUp(): void {
		// na CLI do phpunit estes apps não vêm carregados (na web o Nextcloud os carrega)
		$apps = Server::get(IAppManager::class);
		$apps->loadApp('notifications');
		$apps->loadApp('activity');
		$this->clean();
	}

	protected function tearDown(): void {
		$this->clean();
		$config = Server::get(IConfig::class);
		foreach (self::USERS as $uid) {
			foreach (['assigned', 'mention', 'comment', 'status', 'created', 'member'] as $t) {
				$config->deleteUserValue($uid, 'activity', 'notify_stream_bimcde_' . $t);
				$config->deleteUserValue($uid, 'activity', 'notify_email_bimcde_' . $t);
			}
		}
		parent::tearDown();
	}

	private function clean(): void {
		$db = Server::get(IDBConnection::class);
		$q = $db->getQueryBuilder();
		$q->delete('activity')->where($q->expr()->eq('app', $q->createNamedParameter('bimcde')))->executeStatement();
		$q = $db->getQueryBuilder();
		$q->delete('activity_mq')->where($q->expr()->in('amq_affecteduser', $q->createNamedParameter(self::USERS, \OCP\DB\QueryBuilder\IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
		$m = Server::get(\OCP\Notification\IManager::class);
		foreach (self::USERS as $uid) {
			$n = $m->createNotification();
			$n->setApp('bimcde')->setUser($uid);
			$m->markProcessed($n);
		}
	}

	/** @return list<array<string, mixed>> atividades do app, como $uid as vê */
	private function stream(string $uid): array {
		// pelo filtro do app: no fluxo "all" as dezenas de atividades de arquivos de uma instância nova
		// (modelos, montagens, compartilhamentos) empurram as do app para além do limite
		$r = $this->ocs($uid, 'GET', 'apps/activity/api/v2/activity/bimcde', ['limit' => 50]);
		if ($r->getStatusCode() === 304) { // o Activity responde "não modificado" quando não há nada a listar
			return [];
		}
		self::assertSame(200, $r->getStatusCode(), (string)$r->getBody());
		$data = json_decode((string)$r->getBody(), true)['ocs']['data'] ?? [];
		return array_values(array_filter($data, static fn (array $a) => ($a['app'] ?? '') === 'bimcde'));
	}

	/** @return list<string> */
	private function subjects(string $uid): array {
		return array_map(static fn (array $a) => (string)$a['subject'], $this->stream($uid));
	}

	/** Cabeçalhos e o texto dos trechos text/* (quoted-printable ou base64) de uma mensagem do receptor de teste. */
	private static function mailText(string $raw): string {
		$out = [];
		foreach (preg_split('/\r?\n--[^\r\n]+\r?\n/', $raw) ?: [] as $part) {
			[$head, $body] = array_pad(preg_split('/\r?\n\r?\n/', $part, 2) ?: [], 2, '');
			$out[] = $head;
			if (stripos($head, 'Content-Type: text/') === false && !str_starts_with(ltrim($head), 'X-Sink')) {
				continue;
			}
			if (stripos($head, 'base64') !== false) {
				$body = (string)base64_decode($body);
			} elseif (stripos($head, 'quoted-printable') !== false) {
				$body = quoted_printable_decode($body);
			}
			$out[] = $body;
		}
		return implode("\n", $out);
	}

	public function testStreamShowsTheEventsInEachLanguage(): void {
		$p = $this->setupProject();
		$this->clean();
		$topics = Server::get(TopicService::class);
		$comments = Server::get(CommentService::class);
		$t = $topics->create($p, 'arq1', ['title' => 'Colisão no eixo B', 'topic_type' => 'clash', 'assigned_to' => 'ele1']);

		// responsável em pt_BR
		$ele = $this->stream('ele1');
		$this->assertCount(1, $ele);
		$this->assertStringContainsString('atribuiu a você o apontamento ' . $p->getCode() . '-0001 Colisão no eixo B', (string)$ele[0]['subject']);
		$this->assertStringContainsString('#/projects/' . $p->getId() . '/issues/' . $t['guid'], (string)$ele[0]['link']);
		$this->assertSame('bimcde_assigned', $ele[0]['type']);
		// o ator não vê a própria ação; o leitor nada
		$this->assertSame([], $this->stream('arq1'));
		$this->assertSame([], $this->stream('leitor1'));
		// a coordenação (lead, pt_BR) vê a criação
		$this->assertStringContainsString('criou o apontamento', $this->subjects('coord1')[0]);

		// situação mudada pelo responsável: o autor (en) vê em inglês
		$topics->update($p, 'ele1', $t['guid'], ['topic_status' => 'resolved']);
		$this->assertStringContainsString('changed the status of', $this->subjects('arq1')[0]);
		$this->assertStringContainsString('to Resolved', $this->subjects('arq1')[0]);

		// comentário com menção: o mencionado vê só a menção; o autor vê o comentário
		$this->clean();
		$comments->create($p, 'coord1', $t['guid'], ['comment' => 'Veja @ele1']);
		$this->assertCount(1, $this->stream('ele1'));
		$this->assertStringContainsString('mencionou você em', $this->subjects('ele1')[0]);
		$this->assertStringContainsString('commented on', $this->subjects('arq1')[0]);
		$this->assertSame([], $this->stream('coord1'));
	}

	public function testMembershipActivityAndTheUsersChoice(): void {
		$p = $this->setupProject();
		$this->clean();
		$ms = Server::get(MemberService::class);
		// o app Activity do NC 35 grava o evento sempre e não filtra o fluxo pela escolha "stream" do
		// usuário (só e-mail e notificação push dependem dela); aqui se confere o texto, em inglês
		$m = $ms->add($p->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Reader, null, 'gestor1');
		$this->assertCount(1, $this->stream('contratante1'));
		$this->assertStringContainsString('added you to the project ' . $p->getCode() . ' as Reader', $this->subjects('contratante1')[0]);
		$this->assertSame('bimcde_member', $this->stream('contratante1')[0]['type']);
		$ms->end($m->getId(), 'gestor1', 'fim do contrato');
		$this->assertCount(2, $this->stream('contratante1'));
		// quem encerrou a participação não vê a própria ação
		$this->assertSame([], $this->stream('gestor1'));
	}

	public function testEmailQueueFollowsTheUsersChoiceAndTheDigestIsSentInTheUsersLanguage(): void {
		$p = $this->setupProject();
		$this->clean();
		$config = Server::get(IConfig::class);
		$topics = Server::get(TopicService::class);
		$db = Server::get(IDBConnection::class);
		$queued = function (string $uid) use ($db): int {
			$q = $db->getQueryBuilder();
			return (int)$q->select($q->func()->count('*'))->from('activity_mq')->where($q->expr()->eq('amq_affecteduser', $q->createNamedParameter($uid)))->andWhere($q->expr()->eq('amq_appid', $q->createNamedParameter('bimcde')))->executeQuery()->fetchOne();
		};

		// padrão: atribuição vai por e-mail (a comentário/situação, não)
		$t = $topics->create($p, 'arq1', ['title' => 'Colisão', 'topic_type' => 'clash', 'assigned_to' => 'ele1']);
		$this->assertSame(1, $queued('ele1'), 'atribuição entra na fila de e-mail por padrão');
		$topics->update($p, 'ele1', $t['guid'], ['topic_status' => 'resolved']);
		$this->assertSame(0, $queued('arq1'), 'mudança de situação não envia e-mail por padrão');

		// o usuário liga o e-mail da situação e desliga o da atribuição
		$config->setUserValue('arq1', 'activity', 'notify_email_bimcde_status', '1');
		$config->setUserValue('ele1', 'activity', 'notify_email_bimcde_assigned', '0');
		$topics->update($p, 'ele1', $t['guid'], ['topic_status' => 'closed']);
		$this->assertSame(1, $queued('arq1'));
		$t2 = $topics->create($p, 'arq1', ['title' => 'Outro', 'topic_type' => 'question', 'assigned_to' => 'ele1']);
		$this->assertSame(1, $queued('ele1'), 'a atribuição desligada não entrou na fila');
		$this->assertNotSame('', $t2['guid']);

		// digest de verdade, se houver receptor SMTP de teste
		$sink = @fsockopen('127.0.0.1', 1025, $errno, $errstr, 1);
		if ($sink === false || !is_dir(self::MAIL_DIR)) {
			$this->markTestIncomplete('Sem receptor SMTP de teste em 127.0.0.1:1025 (dev/tools/smtp-sink.py): o envio do digest não foi conferido.');
		}
		fclose($sink);
		$since = time() - 1;
		Server::get(\OCA\Activity\MailQueueHandler::class)->sendEmails(100, time() + 5, true); // o envio forçado só pega o que é anterior ao instante dado
		$bodies = [];
		foreach (glob(self::MAIL_DIR . '/*.eml') ?: [] as $file) {
			if (filemtime($file) >= $since) {
				$raw = (string)file_get_contents($file);
				$msg = \Symfony\Component\Mime\Email::class;
				$bodies[] = quoted_printable_decode($raw);
			}
		}
		$all = implode("\n---\n", $bodies);
		$this->assertStringContainsString('arq1@example.test', $all);
		$this->assertStringContainsString('changed the status of', $all, 'arq1 (en) recebe o digest em inglês');
	}
}
