<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "The <strong>status</strong> of an issue I created or follow changes". */
class StatusSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::STATUS;
	}

	public function getName(): string {
		return $this->l->t('The <strong>status</strong> of an issue I created or follow changes');
	}

	public function getPriority(): int {
		return 12;
	}

	public function isDefaultEnabledMail(): bool {
		return false;
	}
}
