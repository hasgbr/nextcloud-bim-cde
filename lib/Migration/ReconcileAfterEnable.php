<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Migration;

use OCA\BimCde\Service\ReconciliationService;
use OCP\IL10N;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;

/**
 * Passo `post-migration`: o Nextcloud o roda a cada `occ app:enable` (e ativação pela interface) de um
 * app já instalado e a cada atualização do app. Registra a janela em que o app ficou fora e agenda a
 * reconciliação (P.1). Nunca falha a ativação.
 */
class ReconcileAfterEnable implements IRepairStep {
	public function __construct(
		private readonly ReconciliationService $reconciliation,
		private readonly IL10N $l,
	) {
	}

	public function getName(): string {
		return $this->l->t('Schedule the CDE BIM reconciliation after enabling or updating the app');
	}

	public function run(IOutput $output): void {
		$window = $this->reconciliation->schedule('install');
		if ($window !== null) {
			$output->warning($this->l->t('The CDE BIM app was off since %s (UTC). A reconciliation of the projects was scheduled for the next cron run; to run it now: occ bimcde:reconcile', [gmdate('Y-m-d H:i', $window['from'])]));
		} else {
			$output->info($this->l->t('A reconciliation of the projects was scheduled for the next cron run.'));
		}
	}
}
