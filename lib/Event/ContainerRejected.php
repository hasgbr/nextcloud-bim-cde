<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/** Contêiner rejeitado na revisão (decisão A, 5.3), com o motivo. */
class ContainerRejected extends ContainerEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		int $containerId,
		string $containerCode,
		?int $teamId,
		?int $revision,
		?string $author,
		private readonly string $reason,
	) {
		parent::__construct($projectId, $projectCode, $actor, $containerId, $containerCode, $teamId, $revision, $author);
	}

	public function getReason(): string {
		return $this->reason;
	}
}
