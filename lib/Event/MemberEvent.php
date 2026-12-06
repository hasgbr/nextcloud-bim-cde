<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Event;

/**
 * Evento sobre uma participação na obra (de um usuário ou de um grupo).
 */
abstract class MemberEvent extends BimCdeEvent {
	public function __construct(
		int $projectId,
		string $projectCode,
		?string $actor,
		private readonly int $memberId,
		private readonly string $principalType,
		private readonly string $principalId,
		private readonly string $role,
		private readonly ?int $teamId,
	) {
		parent::__construct($projectId, $projectCode, $actor);
	}

	public function getMemberId(): int {
		return $this->memberId;
	}

	/** `user` ou `group` */
	public function getPrincipalType(): string {
		return $this->principalType;
	}

	public function getPrincipalId(): string {
		return $this->principalId;
	}

	/** código do papel (`Role::value`) */
	public function getRole(): string {
		return $this->role;
	}

	public function getTeamId(): ?int {
		return $this->teamId;
	}
}
