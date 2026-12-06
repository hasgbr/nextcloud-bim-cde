<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Participação encerrada (o registro fica; só o acesso acaba).
 */
class MemberEnded extends MemberEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		int $memberId,
		string $principalType,
		string $principalId,
		string $role,
		?int $teamId,
		private readonly ?string $reason,
	) {
		parent::__construct($projectId, $projectCode, $actor, $memberId, $principalType, $principalId, $role, $teamId);
	}

	public function getReason(): ?string {
		return $this->reason;
	}
}
