<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Service\AuditService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `occ bimcde:backup:mark-verified`: registra que o administrador **testou uma restauração** do
 * backup (banco + dados + config.php). O setup check mostra a data e avisa quando está velha.
 */
class BackupMarkVerified extends Base {
	public const KEY = 'backup_verified_at';

	public function __construct(
		private readonly IAppConfig $config,
		private readonly ITimeFactory $time,
		private readonly AuditService $audit,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:backup:mark-verified')
			->setDescription($this->l->t('Record that a restoration of the backup was tested today'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$now = $this->time->getTime();
		$this->config->setValueInt(Application::APP_ID, self::KEY, $now);
		$this->audit->log(null, self::ACTOR, 'backup.verified', null, null, ['at' => $now]);
		$output->writeln($this->l->t('Backup verification recorded: %s.', [gmdate('Y-m-d', $now)]));
		return self::SUCCESS;
	}
}
