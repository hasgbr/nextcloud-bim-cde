<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\PackageService;
use OCA\BimCde\Service\ReviewService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A cada 10 minutos retoma pedidos de revisão que ficaram presos em `freezing` ou `approving` (o
 * Nextcloud remove um QueuedJob da fila antes de executá-lo: se o processo morre no meio da cópia, nada
 * o reexecutaria). `ReviewService::recoverStuck` só mexe em pedidos parados há mais de
 * `review_stuck_minutes` (padrão 60) e `process()` é idempotente.
 */
class ReviewRecoveryJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ReviewService $service,
		private readonly PackageService $packages,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(10 * 60);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run(mixed $argument): void {
		try {
			$n = $this->service->recoverStuck();
			if ($n > 0) {
				$this->logger->info('bimcde: ' . $n . ' pedidos de revisão retomados', ['app' => 'bimcde']);
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: falha ao retomar pedidos de revisão', ['app' => 'bimcde', 'exception' => $e]);
		}
		try {
			$n = $this->packages->recoverStuck();
			if ($n > 0) {
				$this->logger->info('bimcde: ' . $n . ' pacotes de entrega retomados', ['app' => 'bimcde']);
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: falha ao retomar pacotes de entrega', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
