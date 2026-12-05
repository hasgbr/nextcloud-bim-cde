<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\ServiceAccountHardening;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:service-account:harden`: tira da conta de serviço qualquer credencial utilizável
 * (senha aleatória descartada, sem e-mail, tokens revogados) e bloqueia o login dela. A conta
 * continua ativa. Pode ser repetido sem prejuízo.
 */
class ServiceAccountHarden extends Base {
	public function __construct(
		private readonly ServiceAccountHardening $hardening,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:service-account:harden')
			->setDescription($this->l->t('Remove every usable credential of the service account and block its login (the account stays enabled)'))
			->addOption('account', null, InputOption::VALUE_REQUIRED, $this->l->t('Account to protect (default: the service account)'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$account = $input->getOption('account');
			$user = $this->hardening->harden(is_string($account) && $account !== '' ? $account : null, self::ACTOR);
			$output->writeln($this->l->t('Account %s protected: random password discarded, tokens revoked, login blocked. The account remains enabled.', [$user->getUID()]));
			$output->writeln('<comment>' . $this->l->t('Never delete or transfer this account: it owns the files of every project.') . '</comment>');
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
