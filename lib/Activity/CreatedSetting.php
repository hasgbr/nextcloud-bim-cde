<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "A <strong>new issue</strong> is created in a project I coordinate". */
class CreatedSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::CREATED;
	}

	public function getName(): string {
		return $this->l->t('A <strong>new issue</strong> is created in a project I coordinate');
	}

	public function getPriority(): int {
		return 14;
	}

	public function isDefaultEnabledMail(): bool {
		return false;
	}
}
