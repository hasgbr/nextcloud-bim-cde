<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "An issue is <strong>assigned</strong> to me". */
class AssignedSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::ASSIGNED;
	}

	public function getName(): string {
		return $this->l->t('An issue is <strong>assigned</strong> to me');
	}

	public function getPriority(): int {
		return 10;
	}

	public function isDefaultEnabledMail(): bool {
		return true;
	}
}
