<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Listener;

use OCA\BimCde\Event\CommentAdded;
use OCA\BimCde\Event\ContainerApproved;
use OCA\BimCde\Event\ContainerRejected;
use OCA\BimCde\Event\ContainerSubmitted;
use OCA\BimCde\Event\DueDateApproaching;
use OCA\BimCde\Event\MemberAdded;
use OCA\BimCde\Event\MemberEnded;
use OCA\BimCde\Event\PackageAccepted;
use OCA\BimCde\Event\PackageAuthorized;
use OCA\BimCde\Event\PackageRejected;
use OCA\BimCde\Event\TopicAssigned;
use OCA\BimCde\Event\TopicCreated;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Event\UserMentioned;
use OCA\BimCde\Listener\NotificationListener;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Notification\DeliveryPlanner;
use OCA\BimCde\Notification\NotificationSender;
use OCA\BimCde\Notification\Recipients;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/** Matriz evento × destinatário da etapa 4.2 (docs/notifications.md). */
class NotificationListenerTest extends TestCase {
	private NotificationSender&MockObject $sender;
	private Recipients&MockObject $recipients;
	private NotificationListener $listener;
	/** @var list<array{0: string, 1: string, 2: array<string, mixed>, 3: string, 4: string}> */
	private array $sent = [];

	protected function setUp(): void {
		$this->sent = [];
		$this->sender = $this->createMock(NotificationSender::class);
		$this->sender->method('send')->willReturnCallback(function (string $uid, string $subject, array $params, string $type, string $id): void {
			$this->sent[] = [$uid, $subject, $params, $type, $id];
		});
		$this->recipients = $this->createMock(Recipients::class);
		$this->recipients->method('enabled')->willReturn(true);
		$this->recipients->method('canSeeIssues')->willReturnCallback(static fn (string $uid) => $uid !== 'leitor1' && $uid !== 'saiu');
		$this->listener = new NotificationListener($this->sender, new DeliveryPlanner($this->recipients), $this->createMock(\Psr\Log\LoggerInterface::class));
	}

	/** @return list<string> */
	private function to(?string $subject = null): array {
		return array_values(array_map(static fn (array $s) => $s[0], array_filter($this->sent, static fn (array $s) => $subject === null || $s[1] === $subject)));
	}

	/** @return array<string, mixed> */
	private function topic(?string $actor, ?string $assigned, string $author = 'arq1'): array {
		return ['projectId' => 7, 'projectCode' => 'OBR1', 'actor' => $actor, 'topicGuid' => '11111111-1111-4111-8111-111111111111', 'serverAssignedId' => 'OBR1-0001', 'title' => 'Colisão', 'creationAuthor' => $author, 'assignedTo' => $assigned];
	}

	public function testAssignedGoesToTheAssigneeOnly(): void {
		$this->listener->handle(new TopicAssigned(...$this->topic('arq1', 'ele1'), previous: null));
		$this->assertSame(['ele1'], $this->to());
		$this->assertSame('topic_assigned', $this->sent[0][1]);
		$this->assertSame(['project' => 'OBR1', 'project_id' => 7, 'guid' => '11111111-1111-4111-8111-111111111111', 'ref' => 'OBR1-0001', 'title' => 'Colisão', 'actor' => 'arq1'], $this->sent[0][2]);
	}

	public function testDueDateGoesToTheAssigneeWithoutActor(): void {
		foreach ([[3, 'topic_due_soon'], [1, 'topic_due_soon'], [0, 'topic_due_today'], [-2, 'topic_overdue']] as [$days, $subject]) {
			$this->sent = [];
			$this->listener->handle(new DueDateApproaching(...$this->topic(null, 'ele1'), dueDate: '2026-12-09', daysLeft: $days));
			$this->assertSame(['ele1'], $this->to(), "dias $days");
			$this->assertSame($subject, $this->sent[0][1]);
			$this->assertSame(['due' => '2026-12-09', 'days' => $days], array_intersect_key($this->sent[0][2], ['due' => 1, 'days' => 1]));
			$this->assertNull($this->sent[0][2]['actor']);
		}
		// sem responsável, ou responsável que já não vê apontamentos: ninguém
		$this->sent = [];
		$this->listener->handle(new DueDateApproaching(...$this->topic(null, null), dueDate: '2026-12-09', daysLeft: 0));
		$this->listener->handle(new DueDateApproaching(...$this->topic(null, 'leitor1'), dueDate: '2026-12-09', daysLeft: 0));
		$this->assertSame([], $this->sent);
	}

	public function testAFailureWithOneRecipientDoesNotStopTheOthers(): void {
		$calls = [];
		$sender = $this->createMock(NotificationSender::class);
		$sender->method('send')->willReturnCallback(function (string $uid) use (&$calls): void {
			$calls[] = $uid;
			if ($uid === 'arq1') {
				throw new \RuntimeException('boom');
			}
		});
		$logger = $this->createMock(\Psr\Log\LoggerInterface::class);
		$logger->expects($this->once())->method('warning');
		(new NotificationListener($sender, new DeliveryPlanner($this->recipients), $logger))
			->handle(new TopicStatusChanged(...$this->topic('coord1', 'ele1', 'arq1'), from: 'open', to: 'resolved'));
		$this->assertSame(['arq1', 'ele1'], $calls, 'o segundo destinatário foi avisado apesar da falha do primeiro');
	}

	public function testNeverNotifiesTheActor(): void {
		$this->listener->handle(new TopicAssigned(...$this->topic('ele1', 'ele1'), previous: null));
		$this->assertSame([], $this->sent);
		$this->listener->handle(new TopicStatusChanged(...$this->topic('arq1', 'ele1'), from: 'open', to: 'closed'));
		$this->assertSame(['ele1'], $this->to('topic_status_changed'));
	}

	public function testStatusChangeGoesToAuthorAndAssigneeOnce(): void {
		$this->listener->handle(new TopicStatusChanged(...$this->topic('coord1', 'ele1', 'arq1'), from: 'open', to: 'resolved'));
		$this->assertSame(['arq1', 'ele1'], $this->to());
		$this->assertSame(['from' => 'open', 'to' => 'resolved'], array_intersect_key($this->sent[0][2], ['from' => 1, 'to' => 1]));

		// autor e responsável são a mesma pessoa: uma notificação só
		$this->sent = [];
		$this->listener->handle(new TopicStatusChanged(...$this->topic('coord1', 'arq1', 'arq1'), from: 'open', to: 'closed'));
		$this->assertSame(['arq1'], $this->to());
	}

	public function testIssueEventsSkipPeopleWhoCannotSeeIssuesAnymore(): void {
		$this->listener->handle(new TopicStatusChanged(...$this->topic('coord1', 'saiu', 'leitor1'), from: 'open', to: 'closed'));
		$this->assertSame([], $this->sent);
	}

	public function testCommentGoesToAuthorAndAssigneeWithTheCommentAsObject(): void {
		$this->listener->handle(new CommentAdded(...$this->topic('ele1', 'ele1', 'arq1'), commentGuid: 'c-1'));
		$this->assertSame(['arq1'], $this->to());
		$this->assertSame(['comment', 'c-1'], [$this->sent[0][3], $this->sent[0][4]]);
	}

	public function testMentionReplacesTheCommentNotice(): void {
		// o comentário traz a lista de mencionados: quem está nela recebe só a menção
		$this->listener->handle(new CommentAdded(...$this->topic('coord1', 'ele1', 'arq1'), commentGuid: 'c-1', mentioned: ['ele1']));
		$this->assertSame(['arq1'], $this->to('comment_added'));
		$this->listener->handle(new UserMentioned(...$this->topic('coord1', 'ele1', 'arq1'), commentGuid: 'c-1', mentioned: 'ele1'));
		$this->assertSame(['ele1'], $this->to('user_mentioned'));
	}

	public function testMentionNeverReachesTheAuthorOrSomeoneWhoCannotSeeIssues(): void {
		$this->listener->handle(new UserMentioned(...$this->topic('arq1', null), commentGuid: 'c-1', mentioned: 'arq1'));
		$this->listener->handle(new UserMentioned(...$this->topic('arq1', null), commentGuid: 'c-1', mentioned: 'leitor1'));
		$this->assertSame([], $this->sent);
	}

	public function testNewIssueAlertsTheLeadsExceptTheAssigneeAndTheActor(): void {
		$this->recipients->method('withRoles')->willReturn(['coord1', 'ele1', 'arq1']);
		$this->listener->handle(new TopicCreated(...$this->topic('arq1', 'ele1')));
		$this->assertSame(['coord1'], $this->to('topic_created'));
	}

	public function testMemberEventsGoToThePersonOnly(): void {
		$this->listener->handle(new MemberAdded(7, 'OBR1', 'gestor1', 5, 'user', 'ele1', 'team_member', 3));
		$this->listener->handle(new MemberEnded(7, 'OBR1', 'gestor1', 5, 'user', 'ele1', 'team_member', 3, 'fim do contrato'));
		$this->listener->handle(new MemberAdded(7, 'OBR1', 'gestor1', 6, 'group', 'equipe-x', 'reader', null));
		$this->assertSame(['ele1', 'ele1'], $this->to());
		$this->assertSame(['member_added', 'member_ended'], array_column($this->sent, 1));
		$this->assertSame('fim do contrato', $this->sent[1][2]['reason']);
		$this->assertSame('team_member', $this->sent[0][2]['role']);
		// a própria pessoa fazendo a ação não se avisa
		$this->sent = [];
		$this->listener->handle(new MemberEnded(7, 'OBR1', 'ele1', 5, 'user', 'ele1', 'team_member', 3, null));
		$this->assertSame([], $this->sent);
	}

	public function testContainerDecisionMatrix(): void {
		$this->recipients->method('withRoles')->willReturnCallback(static fn (int $p, array $roles, ?int $team) => $roles === [Role::TeamLead] && $team === 3 ? ['ele_lider', 'ele1'] : []);
		$this->listener->handle(new ContainerSubmitted(7, 'OBR1', 'ele1', 9, 'OBR1-ELE-001', 3, 1, 'ele1'));
		$this->assertSame(['ele_lider'], $this->to('container_submitted'));

		$this->sent = [];
		$this->listener->handle(new ContainerApproved(7, 'OBR1', 'ele_lider', 9, 'OBR1-ELE-001', 3, 1, 'ele1'));
		$this->listener->handle(new ContainerRejected(7, 'OBR1', 'ele_lider', 9, 'OBR1-ELE-001', 3, 1, 'ele1', 'faltou a legenda'));
		$this->assertSame(['ele1', 'ele1'], $this->to());
		$this->assertSame(['container_approved', 'container_rejected'], array_column($this->sent, 1));
		$this->assertSame('faltou a legenda', $this->sent[1][2]['reason']);
		$this->assertSame(['container', '9'], [$this->sent[0][3], $this->sent[0][4]]);
	}

	public function testPackageDecisionMatrix(): void {
		$this->recipients->method('withRoles')->willReturnCallback(static fn (int $p, array $roles) => match ($roles) {
			[Role::Appointing] => ['contratante1'],
			[Role::Lead] => ['coord1'],
			default => [],
		});
		$this->listener->handle(new PackageAuthorized(7, 'OBR1', 'coord1', 4, 'Entrega 1'));
		$this->listener->handle(new PackageAccepted(7, 'OBR1', 'contratante1', 4, 'Entrega 1'));
		$this->listener->handle(new PackageRejected(7, 'OBR1', 'contratante1', 4, 'Entrega 1', 'sem ART'));
		$this->assertSame(['contratante1', 'coord1', 'coord1'], $this->to());
		$this->assertSame(['package_authorized', 'package_accepted', 'package_rejected'], array_column($this->sent, 1));
		$this->assertSame('sem ART', $this->sent[2][2]['reason']);
	}

	public function testDisabledAccountsAreSkipped(): void {
		$recipients = $this->createMock(Recipients::class);
		$recipients->method('enabled')->willReturn(false);
		$recipients->method('canSeeIssues')->willReturn(true);
		(new NotificationListener($this->sender, new DeliveryPlanner($recipients), $this->createMock(\Psr\Log\LoggerInterface::class)))->handle(new TopicAssigned(...$this->topic('arq1', 'ele1'), previous: null));
		$this->assertSame([], $this->sent);
	}
}
