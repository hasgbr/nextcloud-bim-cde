<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Responsável do apontamento alterado (inclui a atribuição na criação, com `previous` nulo).
 */
class TopicAssigned extends TopicEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		string $topicGuid,
		string $serverAssignedId,
		string $title,
		string $creationAuthor,
		?string $assignedTo,
		private readonly ?string $previous,
	) {
		parent::__construct($projectId, $projectCode, $actor, $topicGuid, $serverAssignedId, $title, $creationAuthor, $assignedTo);
	}

	/** responsável anterior; nulo se não havia (o novo está em `getAssignedTo()`) */
	public function getPrevious(): ?string {
		return $this->previous;
	}
}
