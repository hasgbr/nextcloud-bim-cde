<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server\Service;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Event\BimCdeEvent;
use OCA\BimCde\Event\CommentAdded;
use OCA\BimCde\Event\MemberAdded;
use OCA\BimCde\Event\MemberEnded;
use OCA\BimCde\Event\TopicAssigned;
use OCA\BimCde\Event\TopicCreated;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Event\UserMentioned;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\Bcf\CommentService;
use OCA\BimCde\Service\Bcf\TopicService;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Tests\Server\Api\BcfApiTestCase;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\Server;

/**
 * Etapa 4.1: cada serviço dispara o evento tipado certo, com os dados certos, e só depois de gravar.
 * Os serviços rodam dentro do processo do teste, com um ouvinte que registra tudo.
 */
class BcfEventsTest extends BcfApiTestCase {
	/** @var list<BimCdeEvent> */
	private array $seen = [];

	protected function setUp(): void {
		$this->seen = [];
		$d = Server::get(IEventDispatcher::class);
		foreach ([TopicCreated::class, TopicAssigned::class, TopicStatusChanged::class, CommentAdded::class, UserMentioned::class, MemberAdded::class, MemberEnded::class] as $class) {
			$d->addListener($class, function (BimCdeEvent $e): void {
				$this->seen[] = $e;
			});
		}
	}

	/** @return list<class-string> */
	private function kinds(): array {
		return array_map(static fn (BimCdeEvent $e) => $e::class, $this->seen);
	}

	public function testTopicLifecycleEvents(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$this->seen = [];

		$t = $topics->create($p, 'arq1', ['title' => 'Colisão no eixo B', 'topic_type' => 'clash', 'assigned_to' => 'ele1']);
		$this->assertSame([TopicCreated::class, TopicAssigned::class], $this->kinds());
		/** @var TopicCreated $created */
		$created = $this->seen[0];
		$this->assertSame($p->getId(), $created->getProjectId());
		$this->assertSame($p->getCode(), $created->getProjectCode());
		$this->assertSame('arq1', $created->getActor());
		$this->assertSame($t['guid'], $created->getTopicGuid());
		$this->assertSame($p->getCode() . '-0001', $created->getServerAssignedId());
		$this->assertSame('Colisão no eixo B', $created->getTitle());
		$this->assertSame('ele1', $created->getAssignedTo());
		/** @var TopicAssigned $assigned */
		$assigned = $this->seen[1];
		$this->assertNull($assigned->getPrevious());

		// o responsável muda só a situação
		$this->seen = [];
		$topics->update($p, 'ele1', $t['guid'], ['topic_status' => 'resolved']);
		$this->assertSame([TopicStatusChanged::class], $this->kinds());
		/** @var TopicStatusChanged $st */
		$st = $this->seen[0];
		$this->assertSame(['open', 'resolved', 'ele1'], [$st->getFrom(), $st->getTo(), $st->getActor()]);

		// o autor passa o apontamento para outra pessoa
		$this->seen = [];
		$topics->update($p, 'arq1', $t['guid'], ['assigned_to' => 'coord1']);
		$this->assertSame([TopicAssigned::class], $this->kinds());
		/** @var TopicAssigned $re */
		$re = $this->seen[0];
		$this->assertSame(['ele1', 'coord1'], [$re->getPrevious(), $re->getAssignedTo()]);

		// reenviar os mesmos valores não é mudança: nenhum evento
		$this->seen = [];
		$topics->update($p, 'arq1', $t['guid'], ['assigned_to' => 'coord1', 'topic_status' => 'resolved']);
		$this->assertSame([], $this->kinds());

		// tirar o responsável não notifica ninguém
		$topics->update($p, 'arq1', $t['guid'], ['assigned_to' => null]);
		$this->assertSame([], $this->kinds());
	}

	public function testCommentAndMentionEvents(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$comments = Server::get(CommentService::class);
		$t = $topics->create($p, 'arq1', ['title' => 'Pergunta', 'topic_type' => 'question']);
		$this->seen = [];

		$c = $comments->create($p, 'arq1', $t['guid'], ['comment' => '@ele1 e @leitor1 e @arq1 e @nao.existe e ana@example.test, veja']);
		$this->assertSame([CommentAdded::class, UserMentioned::class], $this->kinds());
		/** @var UserMentioned $m */
		$m = $this->seen[1];
		// leitor não vê apontamentos, o autor não é avisado de si mesmo, a conta inexistente e o e-mail não contam
		$this->assertSame('ele1', $m->getMentioned());
		$this->assertSame($c['guid'], $m->getCommentGuid());
		$this->assertSame('arq1', $m->getActor());

		// editar avisa só quem passou a ser mencionado, sem "comentário novo"
		$this->seen = [];
		$comments->update($p, 'arq1', $t['guid'], $c['guid'], ['comment' => '@ele1 e @coord1, veja']);
		$this->assertSame([UserMentioned::class], $this->kinds());
		$this->assertSame('coord1', $this->seen[0]->getMentioned());
	}

	public function testNoEventWhenTheActionIsRefused(): void {
		$p = $this->setupProject();
		$topics = Server::get(TopicService::class);
		$t = $topics->create($p, 'arq1', ['title' => 'x', 'topic_type' => 'comment']);
		$this->seen = [];
		try {
			Server::get(CommentService::class)->create($p, 'leitor1', $t['guid'], ['comment' => '@ele1']);
			$this->fail('o leitor não pode comentar');
		} catch (AccessDeniedException) {
		}
		try {
			$topics->create($p, 'leitor1', ['title' => 'y']);
			$this->fail('o leitor não pode criar');
		} catch (AccessDeniedException) {
		}
		$this->assertSame([], $this->kinds());
	}

	public function testMemberEvents(): void {
		$p = $this->setupProject();
		$ms = Server::get(MemberService::class);
		$this->seen = [];
		$m = $ms->add($p->getId(), Member::PRINCIPAL_USER, 'contratante1', Role::Appointing, null, 'gestor1');
		$this->assertSame([MemberAdded::class], $this->kinds());
		/** @var MemberAdded $a */
		$a = $this->seen[0];
		$this->assertSame([$m->getId(), 'user', 'contratante1', 'appointing', null, 'gestor1', $p->getCode()], [$a->getMemberId(), $a->getPrincipalType(), $a->getPrincipalId(), $a->getRole(), $a->getTeamId(), $a->getActor(), $a->getProjectCode()]);

		$this->seen = [];
		$ms->end($m->getId(), 'gestor1', 'fim do contrato');
		$this->assertSame([MemberEnded::class], $this->kinds());
		/** @var MemberEnded $e */
		$e = $this->seen[0];
		$this->assertSame(['contratante1', 'fim do contrato', $p->getCode()], [$e->getPrincipalId(), $e->getReason(), $e->getProjectCode()]);
	}

	public function testAFailingListenerDoesNotBreakTheAction(): void {
		$p = $this->setupProject();
		Server::get(IEventDispatcher::class)->addListener(TopicCreated::class, static function (): void {
			throw new \RuntimeException('listener com defeito');
		});
		$t = Server::get(TopicService::class)->create($p, 'arq1', ['title' => 'Segue funcionando', 'topic_type' => 'comment']);
		$this->assertSame('Segue funcionando', $t['title']);
	}
}
