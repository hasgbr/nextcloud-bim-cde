<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/** Pacote rejeitado (na autorização ou na aceitação), com o motivo. */
class PackageRejected extends PackageEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		int $packageId,
		string $title,
		private readonly string $reason,
	) {
		parent::__construct($projectId, $projectCode, $actor, $packageId, $title);
	}

	public function getReason(): string {
		return $this->reason;
	}
}
