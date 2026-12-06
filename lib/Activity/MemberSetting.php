<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "My <strong>participation</strong> in a project changes". */
class MemberSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::MEMBER;
	}

	public function getName(): string {
		return $this->l->t('My <strong>participation</strong> in a project changes');
	}

	public function getPriority(): int {
		return 15;
	}

	public function isDefaultEnabledMail(): bool {
		return false;
	}
}
