<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\SetupCheck;

use OCA\BimCde\Service\ReconciliationService;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Mostra o resultado da reconciliação feita depois que o app voltou (P.1) até o administrador
 * conferir (`occ bimcde:reconcile --ack`).
 */
class ReconciliationCheck implements ISetupCheck {
	public function __construct(
		private readonly ReconciliationService $reconciliation,
		private readonly IL10N $l,
	) {
	}

	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return $this->l->t('CDE BIM: reconciliation after the app was off');
	}

	public function run(): SetupResult {
		if ($this->reconciliation->isPending()) {
			return SetupResult::info($this->l->t('The app was enabled or updated and a reconciliation of the projects is waiting for the next cron run. To run it now: occ bimcde:reconcile'));
		}
		$last = $this->reconciliation->last();
		if ($last === null || ((int)($last['findings'] ?? 0) === 0 && ($last['from'] ?? null) === null)) {
			return SetupResult::success($this->l->t('No pending reconciliation.'));
		}
		$when = gmdate('Y-m-d H:i', (int)($last['at'] ?? 0));
		if ((int)($last['findings'] ?? 0) === 0) {
			return SetupResult::info($this->l->t('The app was off from %1$s (UTC); the reconciliation of %2$s found nothing to review. To dismiss: occ bimcde:reconcile --ack', [gmdate('Y-m-d H:i', (int)$last['from']), $when]));
		}
		return SetupResult::warning($this->l->t('The reconciliation of %1$s found %2$d items to review (fixed project structures, integrity problems or files changed in legacy projects while the app was off). See the details with occ bimcde:reconcile --json, then dismiss with occ bimcde:reconcile --ack.', [$when, (int)$last['findings']]));
	}
}
