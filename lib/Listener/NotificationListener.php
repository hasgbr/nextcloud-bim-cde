<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Listener;

use OCA\BimCde\Db\Member as MemberModel;
use OCA\BimCde\Event\BimCdeEvent;
use OCA\BimCde\Event\CommentAdded;
use OCA\BimCde\Event\ContainerApproved;
use OCA\BimCde\Event\ContainerRejected;
use OCA\BimCde\Event\ContainerSubmitted;
use OCA\BimCde\Event\MemberAdded;
use OCA\BimCde\Event\MemberEnded;
use OCA\BimCde\Event\PackageAccepted;
use OCA\BimCde\Event\PackageAuthorized;
use OCA\BimCde\Event\PackageRejected;
use OCA\BimCde\Event\TopicAssigned;
use OCA\BimCde\Event\TopicCreated;
use OCA\BimCde\Event\TopicEvent;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Event\UserMentioned;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Notification\NotificationSender;
use OCA\BimCde\Notification\Recipients;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;

/**
 * Converte os eventos de domínio em notificações do sino (etapa 4.2). A matriz evento × destinatário
 * está em `docs/notifications.md`. Regras comuns:
 *  - nunca se notifica o próprio ator;
 *  - eventos de apontamento só vão para quem ainda vê apontamentos da obra;
 *  - cada pessoa recebe no máximo uma notificação por evento (uids repetidos valem uma vez).
 *
 * @template-implements IEventListener<Event>
 */
class NotificationListener implements IEventListener {
	public function __construct(
		private readonly NotificationSender $sender,
		private readonly Recipients $recipients,
	) {
	}

	public function handle(Event $event): void {
		match (true) {
			$event instanceof TopicCreated => $this->topicCreated($event),
			$event instanceof TopicAssigned => $this->topic($event, 'topic_assigned', [$event->getAssignedTo()]),
			$event instanceof TopicStatusChanged => $this->topic($event, 'topic_status_changed', [$event->getCreationAuthor(), $event->getAssignedTo()], ['from' => $event->getFrom(), 'to' => $event->getTo()]),
			$event instanceof CommentAdded => $this->topic($event, 'comment_added', [$event->getCreationAuthor(), $event->getAssignedTo()], [], 'comment', $event->getCommentGuid()),
			$event instanceof UserMentioned => $this->mention($event),
			$event instanceof MemberAdded => $this->member($event, 'member_added'),
			$event instanceof MemberEnded => $this->member($event, 'member_ended'),
			$event instanceof ContainerSubmitted => $this->container($event, 'container_submitted', $this->recipients->withRoles($event->getProjectId(), [Role::TeamLead], $event->getTeamId())),
			$event instanceof ContainerApproved => $this->container($event, 'container_approved', [$event->getAuthor()]),
			$event instanceof ContainerRejected => $this->container($event, 'container_rejected', [$event->getAuthor()], ['reason' => mb_substr($event->getReason(), 0, 500)]),
			$event instanceof PackageAuthorized => $this->package($event, 'package_authorized', $this->recipients->withRoles($event->getProjectId(), [Role::Appointing])),
			$event instanceof PackageAccepted => $this->package($event, 'package_accepted', $this->recipients->withRoles($event->getProjectId(), [Role::Lead])),
			$event instanceof PackageRejected => $this->package($event, 'package_rejected', $this->recipients->withRoles($event->getProjectId(), [Role::Lead]), ['reason' => mb_substr($event->getReason(), 0, 500)]),
			default => null,
		};
	}

	/** Apontamento novo: avisa a parte fornecedora líder (quem coordena os apontamentos), menos quem já recebe a atribuição. */
	private function topicCreated(TopicCreated $e): void {
		$leads = array_diff($this->recipients->withRoles($e->getProjectId(), [Role::Lead]), [(string)$e->getAssignedTo()]);
		$this->topic($e, 'topic_created', $leads);
	}

	/**
	 * @param array<int, ?string> $uids
	 * @param array<string, mixed> $extra
	 */
	private function topic(TopicEvent $e, string $subject, array $uids, array $extra = [], string $objectType = 'topic', ?string $objectId = null): void {
		$params = $extra + [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'guid' => $e->getTopicGuid(),
			'ref' => $e->getServerAssignedId(),
			'title' => $e->getTitle(),
			'actor' => $e->getActor(),
		];
		foreach ($this->audience($e, $uids) as $uid) {
			if ($this->recipients->canSeeIssues($uid, $e->getProjectId())) {
				$this->sender->send($uid, $subject, $params, $objectType, $objectId ?? $e->getTopicGuid());
			}
		}
	}

	private function mention(UserMentioned $e): void {
		$uid = $e->getMentioned();
		if ($uid === $e->getActor() || !$this->recipients->canSeeIssues($uid, $e->getProjectId())) {
			return;
		}
		// quem é mencionado e também seria avisado do comentário recebe só a menção, que diz mais
		$this->sender->retract($uid, 'comment_added', 'comment', $e->getCommentGuid());
		$this->sender->send($uid, 'user_mentioned', [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'guid' => $e->getTopicGuid(),
			'ref' => $e->getServerAssignedId(),
			'title' => $e->getTitle(),
			'actor' => $e->getActor(),
		], 'comment', $e->getCommentGuid());
	}

	/** Participação: avisa a própria pessoa (só participações de usuário; grupos não geram aviso). */
	private function member(MemberAdded|MemberEnded $e, string $subject): void {
		if ($e->getPrincipalType() !== MemberModel::PRINCIPAL_USER) {
			return;
		}
		$params = [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'role' => $e->getRole(),
			'actor' => $e->getActor(),
		];
		if ($e instanceof MemberEnded && $e->getReason() !== null) {
			$params['reason'] = mb_substr($e->getReason(), 0, 500);
		}
		foreach ($this->audience($e, [$e->getPrincipalId()]) as $uid) {
			$this->sender->send($uid, $subject, $params, 'member', (string)$e->getMemberId());
		}
	}

	/**
	 * @param array<int, ?string> $uids
	 * @param array<string, mixed> $extra
	 */
	private function container(ContainerSubmitted|ContainerApproved|ContainerRejected $e, string $subject, array $uids, array $extra = []): void {
		$params = $extra + [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'container' => $e->getContainerCode(),
			'actor' => $e->getActor(),
		];
		foreach ($this->audience($e, $uids) as $uid) {
			$this->sender->send($uid, $subject, $params, 'container', (string)$e->getContainerId());
		}
	}

	/**
	 * @param list<string> $uids
	 * @param array<string, mixed> $extra
	 */
	private function package(PackageAuthorized|PackageAccepted|PackageRejected $e, string $subject, array $uids, array $extra = []): void {
		$params = $extra + [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'title' => $e->getTitle(),
			'actor' => $e->getActor(),
		];
		foreach ($this->audience($e, $uids) as $uid) {
			$this->sender->send($uid, $subject, $params, 'package', (string)$e->getPackageId());
		}
	}

	/**
	 * Destinatários finais: sem nulos, sem repetição, sem o próprio ator, só contas habilitadas.
	 *
	 * @param array<int, ?string> $uids
	 * @return list<string>
	 */
	private function audience(BimCdeEvent $e, array $uids): array {
		$out = [];
		foreach ($uids as $uid) {
			if ($uid === null || $uid === '' || $uid === $e->getActor() || in_array($uid, $out, true) || !$this->recipients->enabled($uid)) {
				continue;
			}
			$out[] = $uid;
		}
		return $out;
	}
}
