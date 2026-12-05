<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\SetupCheck;

use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Command\BackupMarkVerified;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\SetupCheck\ISetupCheck;
use OCP\SetupCheck\SetupResult;

/**
 * Mostra a data do último teste de restauração do backup, registrado pelo administrador com
 * `occ bimcde:backup:mark-verified` (R-01: o backup é o que protege os arquivos das obras).
 */
class BackupCheck implements ISetupCheck {
	/** Dias sem teste de restauração a partir dos quais o aviso aparece. */
	private const MAX_AGE_DAYS = 180;

	public function __construct(
		private readonly IAppConfig $config,
		private readonly ITimeFactory $time,
		private readonly IL10N $l,
	) {
	}

	public function getCategory(): string {
		return 'system';
	}

	public function getName(): string {
		return $this->l->t('CDE BIM: backup restoration test');
	}

	public function run(): SetupResult {
		$at = $this->config->getValueInt(Application::APP_ID, BackupMarkVerified::KEY, 0);
		if ($at === 0) {
			return SetupResult::warning($this->l->t('No restoration test of the backup was recorded. Test restoring the database, the data folder and config.php together, then run: occ bimcde:backup:mark-verified'));
		}
		$days = intdiv($this->time->getTime() - $at, 86400);
		if ($days > self::MAX_AGE_DAYS) {
			return SetupResult::warning($this->l->t('The last restoration test of the backup was %d days ago (%s). Test again and run: occ bimcde:backup:mark-verified', [$days, gmdate('Y-m-d', $at)]));
		}
		return SetupResult::success($this->l->t('Last restoration test of the backup: %s.', [gmdate('Y-m-d', $at)]));
	}
}
