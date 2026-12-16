<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\ReconciliationService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Roda a reconciliação agendada ao reabilitar ou atualizar o app (P.1), no cron, fora da requisição
 * que ativou o app (a verificação de integridade pode demorar).
 */
class ReconcileJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ReconciliationService $reconciliation,
		private readonly ServiceAccount $serviceAccount,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	protected function run(mixed $argument): void {
		if (!$this->reconciliation->isPending()) {
			return; // já rodou (occ bimcde:reconcile)
		}
		try {
			$this->reconciliation->run(null, $this->serviceAccount->uid());
		} catch (Throwable $e) {
			$this->logger->error('bimcde: falha na reconciliação depois de reabilitar o app', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
