<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Evento sobre um apontamento: leva o que os destinatários e o texto precisam sem nova consulta
 * (identificador legível, título, autor e responsável no momento do evento).
 */
abstract class TopicEvent extends BimCdeEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		private readonly string $topicGuid,
		private readonly string $serverAssignedId,
		private readonly string $title,
		private readonly string $creationAuthor,
		private readonly ?string $assignedTo,
	) {
		parent::__construct($projectId, $projectCode, $actor);
	}

	public function getTopicGuid(): string {
		return $this->topicGuid;
	}

	/** identificador legível por obra, ex. `OBR1-0042` */
	public function getServerAssignedId(): string {
		return $this->serverAssignedId;
	}

	public function getTitle(): string {
		return $this->title;
	}

	public function getCreationAuthor(): string {
		return $this->creationAuthor;
	}

	public function getAssignedTo(): ?string {
		return $this->assignedTo;
	}
}
