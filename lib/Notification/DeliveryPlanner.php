<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Notification;

use OCA\BimCde\Db\Member as MemberModel;
use OCA\BimCde\Event\BimCdeEvent;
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
use OCA\BimCde\Event\TopicEvent;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Event\UserMentioned;
use OCA\BimCde\Model\Role;

/**
 * Decide **quem** é avisado de cada evento de domínio e com que assunto (a matriz evento × destinatário
 * de `docs/notifications.md`). Não envia nada: devolve a lista de `Delivery`, que o sino (4.2) e o
 * Activity/e-mail (4.3) consomem, para os dois sempre concordarem. Regras comuns:
 *  - nunca se avisa o próprio ator;
 *  - eventos de apontamento só vão para quem ainda vê apontamentos da obra;
 *  - cada pessoa recebe no máximo um aviso por evento (uids repetidos valem uma vez);
 *  - quem é mencionado num comentário recebe a menção e não o aviso de comentário.
 */
class DeliveryPlanner {
	public function __construct(
		private readonly Recipients $recipients,
	) {
	}

	/** @return list<Delivery> */
	public function plan(BimCdeEvent $event): array {
		return match (true) {
			$event instanceof TopicCreated => $this->topicCreated($event),
			$event instanceof TopicAssigned => $this->topic($event, 'topic_assigned', [$event->getAssignedTo()]),
			$event instanceof TopicStatusChanged => $this->topic($event, 'topic_status_changed', [$event->getCreationAuthor(), $event->getAssignedTo()], ['from' => $event->getFrom(), 'to' => $event->getTo()]),
			$event instanceof CommentAdded => $this->topic($event, 'comment_added', array_diff([$event->getCreationAuthor(), $event->getAssignedTo()], $event->getMentioned()), [], 'comment', $event->getCommentGuid()),
			$event instanceof UserMentioned => $this->mention($event),
			$event instanceof DueDateApproaching => $this->due($event),
			$event instanceof MemberAdded => $this->member($event, 'member_added'),
			$event instanceof MemberEnded => $this->member($event, 'member_ended'),
			$event instanceof ContainerSubmitted => $this->container($event, 'container_submitted', $this->recipients->withRoles($event->getProjectId(), [Role::TeamLead], $event->getTeamId())),
			$event instanceof ContainerApproved => $this->container($event, 'container_approved', [$event->getAuthor()]),
			$event instanceof ContainerRejected => $this->container($event, 'container_rejected', [$event->getAuthor()], ['reason' => mb_substr($event->getReason(), 0, 500)]),
			$event instanceof PackageAuthorized => $this->package($event, 'package_authorized', $this->recipients->withRoles($event->getProjectId(), [Role::Appointing])),
			$event instanceof PackageAccepted => $this->package($event, 'package_accepted', $this->recipients->withRoles($event->getProjectId(), [Role::Lead])),
			$event instanceof PackageRejected => $this->package($event, 'package_rejected', $this->recipients->withRoles($event->getProjectId(), [Role::Lead]), ['reason' => mb_substr($event->getReason(), 0, 500)]),
			default => [],
		};
	}

	/** Apontamento novo: avisa a parte fornecedora líder (quem coordena os apontamentos), menos quem já recebe a atribuição. */
	private function topicCreated(TopicCreated $e): array {
		$leads = array_diff($this->recipients->withRoles($e->getProjectId(), [Role::Lead]), [(string)$e->getAssignedTo()]);
		return $this->topic($e, 'topic_created', $leads);
	}

	/**
	 * @param array<int, ?string> $uids
	 * @param array<string, mixed> $extra
	 * @return list<Delivery>
	 */
	private function topic(TopicEvent $e, string $subject, array $uids, array $extra = [], string $objectType = 'topic', ?string $objectId = null): array {
		$params = $extra + [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'guid' => $e->getTopicGuid(),
			'ref' => $e->getServerAssignedId(),
			'title' => $e->getTitle(),
			'actor' => $e->getActor(),
		];
		$out = [];
		foreach ($this->audience($e, $uids) as $uid) {
			if ($this->recipients->canSeeIssues($uid, $e->getProjectId())) {
				$out[] = new Delivery($uid, $subject, $params, $objectType, $objectId ?? $e->getTopicGuid(), $e->getProjectId(), $e->getActor());
			}
		}
		return $out;
	}

	/**
	 * Prazo (job diário): avisa só o responsável, sem ator (é o sistema). O assunto distingue "faltam N dias",
	 * "vence hoje" e "venceu".
	 *
	 * @return list<Delivery>
	 */
	private function due(DueDateApproaching $e): array {
		$days = $e->getDaysLeft();
		$subject = $days < 0 ? 'topic_overdue' : ($days === 0 ? 'topic_due_today' : 'topic_due_soon');
		return $this->topic($e, $subject, [$e->getAssignedTo()], ['due' => $e->getDueDate(), 'days' => $days]);
	}

	/** @return list<Delivery> */
	private function mention(UserMentioned $e): array {
		return $this->topic($e, 'user_mentioned', [$e->getMentioned()], [], 'comment', $e->getCommentGuid());
	}

	/**
	 * Participação: avisa a própria pessoa (só participações de usuário; grupos não geram aviso).
	 *
	 * @return list<Delivery>
	 */
	private function member(MemberAdded|MemberEnded $e, string $subject): array {
		if ($e->getPrincipalType() !== MemberModel::PRINCIPAL_USER) {
			return [];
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
		return $this->deliveries($e, [$e->getPrincipalId()], $subject, $params, 'member', (string)$e->getMemberId());
	}

	/**
	 * @param array<int, ?string> $uids
	 * @param array<string, mixed> $extra
	 * @return list<Delivery>
	 */
	private function container(ContainerSubmitted|ContainerApproved|ContainerRejected $e, string $subject, array $uids, array $extra = []): array {
		$params = $extra + [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'container' => $e->getContainerCode(),
			'actor' => $e->getActor(),
		];
		return $this->deliveries($e, $uids, $subject, $params, 'container', (string)$e->getContainerId());
	}

	/**
	 * @param array<int, ?string> $uids
	 * @param array<string, mixed> $extra
	 * @return list<Delivery>
	 */
	private function package(PackageAuthorized|PackageAccepted|PackageRejected $e, string $subject, array $uids, array $extra = []): array {
		$params = $extra + [
			'project' => $e->getProjectCode(),
			'project_id' => $e->getProjectId(),
			'title' => $e->getTitle(),
			'actor' => $e->getActor(),
		];
		return $this->deliveries($e, $uids, $subject, $params, 'package', (string)$e->getPackageId());
	}

	/**
	 * @param array<int, ?string> $uids
	 * @param array<string, mixed> $params
	 * @return list<Delivery>
	 */
	private function deliveries(BimCdeEvent $e, array $uids, string $subject, array $params, string $objectType, string $objectId): array {
		return array_map(
			fn (string $uid) => new Delivery($uid, $subject, $params, $objectType, $objectId, $e->getProjectId(), $e->getActor()),
			$this->audience($e, $uids),
		);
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
