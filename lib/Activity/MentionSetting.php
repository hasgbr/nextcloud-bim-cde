<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "I am <strong>mentioned</strong> in a comment". */
class MentionSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::MENTION;
	}

	public function getName(): string {
		return $this->l->t('I am <strong>mentioned</strong> in a comment');
	}

	public function getPriority(): int {
		return 11;
	}

	public function isDefaultEnabledMail(): bool {
		return true;
	}
}
