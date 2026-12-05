<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\ProtectionUnlockService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:protection:unlock <conta> --reason "…"`: primeira etapa da destrava da exclusão de
 * uma conta protegida. Devolve um código de uso único (10 minutos) para o `…:confirm`.
 */
class ProtectionUnlock extends Base {
	public function __construct(
		private readonly ProtectionUnlockService $unlock,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:protection:unlock')
			->setDescription($this->l->t('Step 1 of 2 to allow deleting a protected account: prints a one-time code'))
			->addArgument('account', InputArgument::REQUIRED, $this->l->t('Protected account (user ID)'))
			->addOption('reason', null, InputOption::VALUE_REQUIRED, $this->l->t('Why the account must be deleted (goes to the audit trail)'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$reason = $input->getOption('reason');
			$code = $this->unlock->request((string)$input->getArgument('account'), is_string($reason) ? $reason : '', self::ACTOR);
			$output->writeln($this->l->t('Code: %s', [$code]));
			$output->writeln($this->l->t('Confirm within 10 minutes with: occ bimcde:protection:confirm <code>. Then one deletion of this account is allowed for 10 minutes.'));
			$output->writeln('<comment>' . $this->l->t('Deleting this account removes the files of every project. Make sure there is a verified backup.') . '</comment>');
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
