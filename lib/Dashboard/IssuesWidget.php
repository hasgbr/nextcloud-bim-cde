<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Dashboard;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\TopicMapper;
use OCA\BimCde\Model\DueDatePolicy;
use OCA\BimCde\Notification\MessageBuilder;
use OCA\BimCde\Notification\Recipients;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Dashboard\IAPIWidgetV2;
use OCP\Dashboard\IButtonWidget;
use OCP\Dashboard\IIconWidget;
use OCP\Dashboard\Model\WidgetButton;
use OCP\Dashboard\Model\WidgetItem;
use OCP\Dashboard\Model\WidgetItems;
use OCP\IL10N;
use OCP\IURLGenerator;

/**
 * Widget do painel "Meus apontamentos e pendências" (etapa 4.4): os apontamentos abertos atribuídos
 * à pessoa, os vencidos primeiro, depois os de prazo mais próximo e por fim os sem prazo. Só entram
 * apontamentos de obras ativas em que a pessoa ainda participa com papel que vê apontamentos (a mesma
 * regra das notificações). As revisões aguardando decisão entram na fase 5.
 */
class IssuesWidget implements IAPIWidgetV2, IIconWidget, IButtonWidget {
	/** Quantos apontamentos candidatos são lidos antes de filtrar por acesso e ordenar. */
	private const CANDIDATES = 200;

	public function __construct(
		private readonly IL10N $l,
		private readonly IURLGenerator $urls,
		private readonly TopicMapper $topics,
		private readonly ProjectMapper $projects,
		private readonly Recipients $recipients,
		private readonly MessageBuilder $messages,
		private readonly ITimeFactory $time,
	) {
	}

	public function getId(): string {
		return 'bimcde_issues';
	}

	public function getTitle(): string {
		return $this->l->t('My issues and tasks');
	}

	public function getOrder(): int {
		return 30;
	}

	public function getIconClass(): string {
		return 'icon-bimcde';
	}

	public function getIconUrl(): string {
		return $this->urls->getAbsoluteURL($this->urls->imagePath(Application::APP_ID, 'app-dark.svg'));
	}

	public function getUrl(): ?string {
		return $this->urls->linkToRouteAbsolute('bimcde.page.index');
	}

	public function load(): void {
	}

	/** @return list<WidgetButton> */
	public function getWidgetButtons(string $userId): array {
		return [new WidgetButton(WidgetButton::TYPE_MORE, $this->urls->linkToRouteAbsolute('bimcde.page.index'), $this->l->t('Open CDE BIM'))];
	}

	public function getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems {
		$limit = max(1, min($limit, 30));
		$now = $this->time->getTime();
		$rows = [];
		$projects = [];
		foreach ($this->topics->findOpenAssignedTo($userId, self::CANDIDATES) as $topic) {
			$pid = $topic->getProjectId();
			if (!array_key_exists($pid, $projects)) {
				$projects[$pid] = $this->visibleProject($userId, $pid);
			}
			if ($projects[$pid] !== null && DueDatePolicy::isOpen($topic->getTopicStatus())) {
				$rows[] = $topic;
			}
		}
		usort($rows, static fn (Topic $a, Topic $b) => self::rank($a) <=> self::rank($b) ?: $b->getId() <=> $a->getId());

		$items = [];
		foreach (array_slice($rows, 0, $limit) as $topic) {
			/** @var Project $project */
			$project = $projects[$topic->getProjectId()];
			$items[] = new WidgetItem(
				trim($topic->getServerAssignedId() . ' ' . $topic->getTitle()),
				$this->subtitle($topic, $project, $now),
				$this->messages->topicLink($project->getId(), $topic->getGuid()),
				$this->getIconUrl(),
				$topic->getGuid(),
			);
		}
		return new WidgetItems($items, $this->l->t('No issues assigned to you'));
	}

	/** Urgência: quanto mais antigo o prazo, mais acima (vencidos ficam no topo); sem prazo, por último. */
	private static function rank(Topic $t): int {
		return $t->getDueDate() ?? PHP_INT_MAX;
	}

	private function visibleProject(string $uid, int $projectId): ?Project {
		try {
			$p = $this->projects->find($projectId);
		} catch (\OCP\AppFramework\Db\DoesNotExistException) {
			return null;
		}
		return $p->getStatus() === Project::STATUS_ACTIVE && $this->recipients->canSeeIssues($uid, $projectId) ? $p : null;
	}

	private function subtitle(Topic $t, Project $p, int $now): string {
		$due = $t->getDueDate();
		$status = $this->messages->statusLabel($this->l, $t->getTopicStatus());
		if ($due === null) {
			return $this->l->t('%1$s · %2$s', [$p->getCode(), $status]);
		}
		$days = DueDatePolicy::daysLeft($due, $now);
		$when = match (true) {
			$days < 0 => $this->l->n('Overdue by %n day', 'Overdue by %n days', -$days),
			$days === 0 => $this->l->t('Due today'),
			default => $this->l->n('Due in %n day', 'Due in %n days', $days),
		};
		return $this->l->t('%1$s · %2$s · %3$s', [$p->getCode(), $status, $when]);
	}
}
