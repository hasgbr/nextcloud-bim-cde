<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Alguém foi mencionado (`@uid`) num comentário e pode ver o apontamento. Um evento por pessoa mencionada.
 */
class UserMentioned extends TopicEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		string $topicGuid,
		string $serverAssignedId,
		string $title,
		string $creationAuthor,
		?string $assignedTo,
		private readonly string $commentGuid,
		private readonly string $mentioned,
	) {
		parent::__construct($projectId, $projectCode, $actor, $topicGuid, $serverAssignedId, $title, $creationAuthor, $assignedTo);
	}

	public function getCommentGuid(): string {
		return $this->commentGuid;
	}

	/** uid de quem foi mencionado */
	public function getMentioned(): string {
		return $this->mentioned;
	}
}
