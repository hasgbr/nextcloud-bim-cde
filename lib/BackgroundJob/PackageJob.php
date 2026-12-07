<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\PackageService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Publica em segundo plano os itens de um pacote aceito (etapa 5.5) quando são muitos ou grandes. O
 * trabalho é idempotente (`PackageService::process` guarda o que já foi publicado), então uma queda no
 * meio é retomada sem duplicar nada. A falha já fica registrada no pacote e na auditoria; aqui só se
 * evita que o job se repita sem fim.
 */
class PackageJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly PackageService $service,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
	}

	/** @param array{package?: int} $argument */
	protected function run(mixed $argument): void {
		if (!is_array($argument) || !isset($argument['package'])) {
			return;
		}
		try {
			$this->service->process((int)$argument['package']);
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: background package job failed', ['app' => 'bimcde', 'exception' => $e]);
		}
	}
}
