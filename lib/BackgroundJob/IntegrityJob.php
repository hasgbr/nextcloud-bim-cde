<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\BackgroundJob;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\IntegrityService;
use OCA\BimCde\Service\IntegrityStore;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Verificação diária de integridade (etapa 5.11): o SHA-256 de uma amostra de 10% das cópias vigentes e de tudo o
 * que mudou desde a última execução, mais existência, tamanho e órfãos de todas. As obras com a verificação mais
 * antiga vêm primeiro, e a execução para depois de `BUDGET` segundos (as demais ficam para a próxima, sem perder a
 * vez: estão mais antigas). `occ bimcde:integrity:verify --full` lê tudo.
 */
class IntegrityJob extends TimedJob {
	/** Segundos que o job pode gastar por execução. */
	private const BUDGET = 1800;

	public function __construct(
		ITimeFactory $time,
		private readonly ProjectMapper $projects,
		private readonly IntegrityService $integrity,
		private readonly IntegrityStore $store,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run(mixed $argument): void {
		$start = time();
		$list = array_values(array_filter($this->projects->findAll(), static fn (Project $p) => $p->getMode() === Project::MODE_ISO));
		usort($list, fn (Project $a, Project $b) => ($this->store->get($a->getId())['at'] ?? 0) <=> ($this->store->get($b->getId())['at'] ?? 0));
		foreach ($list as $p) {
			if (time() - $start > self::BUDGET) {
				$this->logger->info('bimcde: verificação de integridade interrompida por tempo; o restante fica para a próxima execução', ['app' => 'bimcde']);
				return;
			}
			try {
				$this->integrity->run($p, false, null);
			} catch (Throwable $e) {
				$this->logger->warning('bimcde: falha na verificação de integridade da obra ' . $p->getCode(), ['app' => 'bimcde', 'exception' => $e]);
			}
		}
	}
}
