<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\DueDateService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A cada 6 horas (o aviso de cada prazo sai uma vez só; o intervalo curto evita que um atraso do cron ou uma janela de manutenção pule um dia), avisa os responsáveis de apontamentos com prazo em até 3 dias, hoje ou vencido
 * (`DueDateService`; idempotente: rodar de novo no mesmo dia não repete o aviso).
 */
class DueDatesJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly DueDateService $service,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(6 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run(mixed $argument): void {
		try {
			$n = $this->service->run();
			if ($n > 0) {
				$this->logger->info('bimcde: ' . $n . ' avisos de prazo enviados');
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: falha ao avisar prazos', ['exception' => $e]);
		}
	}
}
