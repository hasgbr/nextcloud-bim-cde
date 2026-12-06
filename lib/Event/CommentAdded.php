<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Comentário novo num apontamento.
 */
class CommentAdded extends TopicEvent {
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
		/** @var list<string> */
		private readonly array $mentioned = [],
	) {
		parent::__construct($projectId, $projectCode, $actor, $topicGuid, $serverAssignedId, $title, $creationAuthor, $assignedTo);
	}

	public function getCommentGuid(): string {
		return $this->commentGuid;
	}

	/**
	 * uids mencionados neste comentário que recebem o aviso de menção (um `UserMentioned` cada); quem
	 * consome o comentário não os avisa de novo.
	 *
	 * @return list<string>
	 */
	public function getMentioned(): array {
		return $this->mentioned;
	}
}
