<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/** Evento sobre um pacote de entrega (decisão B, 5.5). */
abstract class PackageEvent extends BimCdeEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		private readonly int $packageId,
		private readonly string $title,
	) {
		parent::__construct($projectId, $projectCode, $actor);
	}

	public function getPackageId(): int {
		return $this->packageId;
	}

	public function getTitle(): string {
		return $this->title;
	}
}
