<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Prazo do apontamento: faltam `daysLeft` dias (3 ou 0) ou já venceu (negativo). Disparado pelo job diário da 4.4.
 */
class DueDateApproaching extends TopicEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		string $topicGuid,
		string $serverAssignedId,
		string $title,
		string $creationAuthor,
		?string $assignedTo,
		private readonly string $dueDate,
		private readonly int $daysLeft,
	) {
		parent::__construct($projectId, $projectCode, $actor, $topicGuid, $serverAssignedId, $title, $creationAuthor, $assignedTo);
	}

	/** data do prazo, `AAAA-MM-DD` */
	public function getDueDate(): string {
		return $this->dueDate;
	}

	/** dias até o prazo; 0 = hoje; negativo = vencido */
	public function getDaysLeft(): int {
		return $this->daysLeft;
	}
}
