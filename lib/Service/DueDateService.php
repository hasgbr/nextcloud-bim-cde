<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\DueNoticeMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TopicMapper;
use OCA\BimCde\Event\DueDateApproaching;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Model\DueDatePolicy;
use OCA\BimCde\Service\Bcf\TopicService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;

/**
 * Avisos de prazo (etapa 4.4). Para cada apontamento aberto, com responsável e prazo próximo ou vencido,
 * dispara `DueDateApproaching` **uma vez por prazo e por tipo** (D-3, D-0 e vencido): o registro em
 * `bimcde_due_notices` (chave única) torna o job idempotente, de modo que rodá-lo duas vezes no mesmo
 * dia, ou duas execuções em paralelo, avisam uma só vez. Mudar o prazo do apontamento rearma o aviso.
 * Obras encerradas não geram aviso.
 */
class DueDateService {
	private const PAGE = 500;
	/** Avisos mais velhos que isto saem da tabela. */
	private const KEEP_DAYS = 180;

	public function __construct(
		private readonly TopicMapper $topics,
		private readonly ProjectMapper $projects,
		private readonly DueNoticeMapper $notices,
		private readonly TopicService $topicService,
		private readonly EventBus $bus,
		private readonly ITimeFactory $time,
		private readonly ProjectAccessService $access,
	) {
	}

	/**
	 * @return int quantos avisos foram disparados nesta execução
	 */
	public function run(?int $now = null): int {
		$now ??= $this->time->getTime();
		// num processo de longa duração (`occ background-job:worker`) os papéis em cache ficariam velhos
		$this->access->clearCache();
		$sent = 0;
		/** @var array<int, ?Project> $projects */
		$projects = [];
		$after = 0;
		do {
			$page = $this->topics->findDueBetween(DueDatePolicy::earliest($now), DueDatePolicy::horizon($now), $after, self::PAGE);
			$already = $this->notices->sentKeys(array_map(static fn ($t) => $t->getGuid(), $page));
			foreach ($page as $topic) {
				$after = max($after, (int)$topic->getId());
				$due = $topic->getDueDate();
				$assignee = $topic->getAssignedTo();
				if ($due === null || $assignee === null || !DueDatePolicy::isOpen($topic->getTopicStatus())) {
					continue;
				}
				$notice = DueDatePolicy::classify($due, $now);
				if ($notice === null || isset($already[DueNoticeMapper::key($topic->getGuid(), $notice['kind'], $due)])) {
					continue;
				}
				$pid = $topic->getProjectId();
				if (!array_key_exists($pid, $projects)) {
					$projects[$pid] = $this->project($pid);
				}
				$project = $projects[$pid];
				if ($project === null || $project->getStatus() !== Project::STATUS_ACTIVE) {
					continue;
				}
				if (!$this->notices->claim($topic->getGuid(), $notice['kind'], $due, $now)) {
					continue;
				}
				$args = $this->topicService->eventArgs($project, null, $topic);
				$this->bus->publish(new DueDateApproaching(...$args, dueDate: gmdate('Y-m-d', $due), daysLeft: $notice['days']));
				$sent++;
			}
		} while (count($page) === self::PAGE);
		$this->notices->purgeOlderThan($now - self::KEEP_DAYS * 86400);
		return $sent;
	}

	private function project(int $id): ?Project {
		try {
			return $this->projects->find($id);
		} catch (DoesNotExistException) {
			return null;
		}
	}
}
