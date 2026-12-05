<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\ProjectTrashService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\BackgroundJob\QueuedJob;

/**
 * Restaura um item da lixeira da obra como a conta de serviço (etapa 1.10).
 *
 * Precisa rodar no cron do sistema (`occ background:cron`): o `files_trashbin` usa o usuário da
 * sessão PHP e só no processo CLI a troca de usuário é segura (docs/research/nc35-trash-1.10.md
 * §2.3). Em outro modo (AJAX ou webcron) o job se reagenda sem fazer nada.
 */
class RestoreTrashItemJob extends QueuedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly ProjectTrashService $service,
		private readonly IJobList $jobs,
	) {
		parent::__construct($time);
	}

	/** @param array{projectId?: int, requestedBy?: string, trashName?: string, fileId?: int} $argument */
	protected function run(mixed $argument): void {
		if (PHP_SAPI !== 'cli') {
			$this->jobs->add(self::class, $argument);
			return;
		}
		if (!is_array($argument) || !isset($argument['projectId'], $argument['requestedBy'], $argument['trashName'], $argument['fileId'])) {
			return;
		}
		$this->service->performRestore((int)$argument['projectId'], (string)$argument['requestedBy'], (string)$argument['trashName'], (int)$argument['fileId']);
	}
}
