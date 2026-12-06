<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "The <strong>due date</strong> of one of my issues is near or has passed". */
class DueSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::DUE;
	}

	public function getName(): string {
		return $this->l->t('The <strong>due date</strong> of one of my issues is near or has passed');
	}

	public function getPriority(): int {
		return 11;
	}

	public function isDefaultEnabledMail(): bool {
		return true;
	}
}
