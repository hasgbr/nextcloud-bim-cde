<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Situação do apontamento alterada (códigos neutros de idioma).
 */
class TopicStatusChanged extends TopicEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		string $topicGuid,
		string $serverAssignedId,
		string $title,
		string $creationAuthor,
		?string $assignedTo,
		private readonly string $from,
		private readonly string $to,
	) {
		parent::__construct($projectId, $projectCode, $actor, $topicGuid, $serverAssignedId, $title, $creationAuthor, $assignedTo);
	}

	public function getFrom(): string {
		return $this->from;
	}

	public function getTo(): string {
		return $this->to;
	}
}
