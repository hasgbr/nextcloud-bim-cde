<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Service\FragmentCacheService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Uma vez por semana, apaga do cache de fragments as entradas cuja origem foi excluída ou
 * modificada (etag diferente) e os envios incompletos antigos.
 */
class FragmentsCleanupJob extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private readonly FragmentCacheService $cache,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(7 * 24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run(mixed $argument): void {
		try {
			$removed = $this->cache->purgeStale();
			if ($removed > 0) {
				$this->logger->info('bimcde: ' . $removed . ' arquivos antigos removidos do cache de fragments');
			}
		} catch (Throwable $e) {
			$this->logger->warning('bimcde: falha ao limpar o cache de fragments', ['exception' => $e]);
		}
	}
}
