<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\ReconciliationService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/**
 * Sinal de vida do app a cada 15 minutos (P.1). Quando o app volta de uma desativação que não passou
 * por ele (atualização do Nextcloud que o desabilita), o último sinal marca o início da janela.
 */
class HeartbeatJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ReconciliationService $reconciliation,
	) {
		parent::__construct($time);
		$this->setInterval(900);
		$this->setTimeSensitivity(self::TIME_SENSITIVE);
	}

	protected function run(mixed $argument): void {
		$this->reconciliation->heartbeat();
	}
}
