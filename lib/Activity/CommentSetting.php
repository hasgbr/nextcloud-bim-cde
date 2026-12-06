<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Activity;

/** Opção "An issue I created or follow receives a <strong>comment</strong>". */
class CommentSetting extends Setting {
	public function getIdentifier(): string {
		return ActivityTypes::COMMENT;
	}

	public function getName(): string {
		return $this->l->t('An issue I created or follow receives a <strong>comment</strong>');
	}

	public function getPriority(): int {
		return 13;
	}

	public function isDefaultEnabledMail(): bool {
		return false;
	}
}
