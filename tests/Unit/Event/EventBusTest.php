<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Unit\Event;

use OCA\BimCde\Event\CommentAdded;
use OCA\BimCde\Event\ContainerApproved;
use OCA\BimCde\Event\ContainerRejected;
use OCA\BimCde\Event\ContainerSubmitted;
use OCA\BimCde\Event\DueDateApproaching;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Event\MemberAdded;
use OCA\BimCde\Event\MemberEnded;
use OCA\BimCde\Event\PackageAccepted;
use OCA\BimCde\Event\PackageAuthorized;
use OCA\BimCde\Event\PackageRejected;
use OCA\BimCde\Event\TopicAssigned;
use OCA\BimCde\Event\TopicCreated;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Event\UserMentioned;
use OCP\EventDispatcher\IEventDispatcher;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class EventBusTest extends TestCase {
	/** @return array<string, mixed> */
	private function topicArgs(): array {
		return ['projectId' => 7, 'projectCode' => 'OBR1', 'actor' => 'arq1', 'topicGuid' => '11111111-1111-4111-8111-111111111111', 'serverAssignedId' => 'OBR1-0001', 'title' => 'Colisão', 'creationAuthor' => 'arq1', 'assignedTo' => 'ele1'];
	}

	public function testPublishDispatchesTheTypedEvent(): void {
		$d = $this->createMock(IEventDispatcher::class);
		$e = new TopicCreated(...$this->topicArgs());
		$d->expects($this->once())->method('dispatchTyped')->with($e);
		(new EventBus($d, $this->createMock(LoggerInterface::class)))->publish($e);
	}

	public function testAFailingListenerIsLoggedAndNeverBreaksTheAction(): void {
		$d = $this->createMock(IEventDispatcher::class);
		$d->method('dispatchTyped')->willThrowException(new \RuntimeException('boom'));
		$log = $this->createMock(LoggerInterface::class);
		$log->expects($this->once())->method('error')->with($this->stringContains(TopicCreated::class));
		(new EventBus($d, $log))->publish(new TopicCreated(...$this->topicArgs()));
	}

	public function testTopicEventsCarryNeutralData(): void {
		$a = $this->topicArgs();
		$created = new TopicCreated(...$a);
		$this->assertSame(7, $created->getProjectId());
		$this->assertSame('OBR1', $created->getProjectCode());
		$this->assertSame('arq1', $created->getActor());
		$this->assertSame('OBR1-0001', $created->getServerAssignedId());
		$this->assertSame('Colisão', $created->getTitle());
		$this->assertSame('arq1', $created->getCreationAuthor());
		$this->assertSame('ele1', $created->getAssignedTo());

		$assigned = new TopicAssigned(...$a, previous: null);
		$this->assertNull($assigned->getPrevious());
		$status = new TopicStatusChanged(...$a, from: 'open', to: 'closed');
		$this->assertSame(['open', 'closed'], [$status->getFrom(), $status->getTo()]);
		$comment = new CommentAdded(...$a, commentGuid: 'c1');
		$this->assertSame('c1', $comment->getCommentGuid());
		$mention = new UserMentioned(...$a, commentGuid: 'c1', mentioned: 'coord1');
		$this->assertSame('coord1', $mention->getMentioned());
		$this->assertSame('c1', $mention->getCommentGuid());
		$due = new DueDateApproaching(...array_merge($a, ['actor' => null]), dueDate: '2026-12-10', daysLeft: 3);
		$this->assertNull($due->getActor());
		$this->assertSame('2026-12-10', $due->getDueDate());
		$this->assertSame(3, $due->getDaysLeft());
	}

	public function testMemberEvents(): void {
		$added = new MemberAdded(7, 'OBR1', 'gestor1', 5, 'user', 'ele1', 'team_member', 3);
		$this->assertSame([5, 'user', 'ele1', 'team_member', 3], [$added->getMemberId(), $added->getPrincipalType(), $added->getPrincipalId(), $added->getRole(), $added->getTeamId()]);
		$ended = new MemberEnded(7, 'OBR1', 'gestor1', 5, 'user', 'ele1', 'team_member', 3, 'fim do contrato');
		$this->assertSame('fim do contrato', $ended->getReason());
		$this->assertSame('ele1', $ended->getPrincipalId());
	}

	public function testContainerAndPackageEventsForPhase5(): void {
		$submitted = new ContainerSubmitted(7, 'OBR1', 'ele1', 9, 'OBR1-ELE-001', 3, 1, 'ele1');
		$this->assertSame([9, 'OBR1-ELE-001', 3, 1], [$submitted->getContainerId(), $submitted->getContainerCode(), $submitted->getTeamId(), $submitted->getRevision()]);
		$approved = new ContainerApproved(7, 'OBR1', 'ele_lider', 9, 'OBR1-ELE-001', 3, 1, 'ele1');
		$this->assertSame('ele1', $approved->getAuthor());
		$this->assertSame('ele_lider', $approved->getActor());
		$rejected = new ContainerRejected(7, 'OBR1', 'ele_lider', 9, 'OBR1-ELE-001', 3, null, 'ele1', 'faltou a legenda');
		$this->assertNull($rejected->getRevision());
		$this->assertSame('faltou a legenda', $rejected->getReason());

		$this->assertSame(4, (new PackageAuthorized(7, 'OBR1', 'coord1', 4, 'Entrega 1'))->getPackageId());
		$this->assertSame('Entrega 1', (new PackageAccepted(7, 'OBR1', 'contratante1', 4, 'Entrega 1'))->getTitle());
		$this->assertSame('sem ART', (new PackageRejected(7, 'OBR1', 'coord1', 4, 'Entrega 1', 'sem ART'))->getReason());
	}
}
