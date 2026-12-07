<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\ReviewService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Congela ou aprova em segundo plano os pedidos de revisão de arquivos grandes (etapa 5.3). O trabalho é
 * idempotente (`ReviewService::process` confere o que já foi feito), então uma queda no meio é retomada
 * sem duplicar nada. A falha já fica registrada no pedido e na auditoria; aqui só se evita que o job
 * se repita sem fim.
 */
class ReviewJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ReviewService $service,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/** @param array{review?: int} $argument */
	protected function run(mixed $argument): void {
		if (!is_array($argument) || !isset($argument['review'])) {
			return;
		}
		try {
			$this->service->process((int)$argument['review']);
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: background review job failed', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
