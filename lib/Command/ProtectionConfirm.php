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
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:protection:confirm <código>`: segunda etapa; libera **uma** exclusão da conta nos
 * 10 minutos seguintes.
 */
class ProtectionConfirm extends Base {
	public function __construct(
		private readonly ProtectionUnlockService $unlock,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:protection:confirm')
			->setDescription($this->l->t('Step 2 of 2: allows one deletion of the protected account for 10 minutes'))
			->addArgument('code', InputArgument::REQUIRED, $this->l->t('Code printed by bimcde:protection:unlock'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$r = $this->unlock->confirm((string)$input->getArgument('code'), self::ACTOR);
			$output->writeln($this->l->t('One deletion of "%s" is allowed until %s.', [$r['uid'], gmdate('Y-m-d H:i:s', $r['until']) . ' UTC']));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
