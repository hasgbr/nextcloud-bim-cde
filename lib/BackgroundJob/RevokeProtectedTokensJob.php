<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\ProtectedAccounts;
use OCA\BimCde\Service\ServiceAccountHardening;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * De hora em hora, apaga os tokens (app passwords e sessões) das contas protegidas. Não há
 * como impedir a criação de um token (`occ user:auth-tokens:add`, webhooks), mas o login com
 * ele já é recusado; este job tira o resíduo (higiene de credenciais).
 */
class RevokeProtectedTokensJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ProtectedAccounts $protected,
		private readonly ServiceAccountHardening $hardening,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run(mixed $argument): void {
		foreach ($this->protected->uids() as $uid) {
			try {
				$this->hardening->revokeTokens($uid);
			} catch (Throwable $e) {
				$this->logger->warning('bimcde: não foi possível revogar os tokens de ' . $uid, ['exception' => $e]);
			}
		}
	}
}
