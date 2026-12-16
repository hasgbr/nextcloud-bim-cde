<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\ReconciliationService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:reconcile [obra] [--since=AAAA-MM-DD[THH:MM]] [--ack] [--json]`: roda agora a reconciliação que o
 * app agenda ao ser reabilitado ou atualizado (P.1), ou marca o último resumo como conferido.
 * **Corrige** pastas, grupos, compartilhamentos e membros das obras ISO (como `bimcde:repair`); nas
 * legadas só lista o que mudou. Sai com 1 se houver algo a revisar.
 */
class Reconcile extends Base {
	public function __construct(
		private readonly ReconciliationService $reconciliation,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:reconcile')
			->setDescription($this->l->t('Reconcile the projects after the app was disabled or updated (fixes ISO projects, lists changes in legacy projects)'))
			->addArgument('project', InputArgument::OPTIONAL, $this->l->t('Project code (default: every project)'))
			->addOption('since', null, InputOption::VALUE_REQUIRED, $this->l->t('Start of the period to look for changes in legacy projects (UTC, e.g. 2026-12-15 or 2026-12-15T08:00); default: the period recorded when the app came back'))
			->addOption('ack', null, InputOption::VALUE_NONE, $this->l->t('Mark the last reconciliation as reviewed (removes the warning) and do nothing else'))
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Print the result as JSON'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			if ((bool)$input->getOption('ack')) {
				$output->writeln($this->reconciliation->acknowledge(self::ACTOR)
					? $this->l->t('Last reconciliation marked as reviewed.')
					: $this->l->t('There is no reconciliation to review.'));
				return self::SUCCESS;
			}
			$since = null;
			$raw = $input->getOption('since');
			if (is_string($raw) && $raw !== '') {
				$parsed = strtotime($raw . ' UTC');
				if ($parsed === false) {
					$output->writeln('<error>' . $this->l->t('Invalid date: %s', [$raw]) . '</error>');
					return self::FAILURE;
				}
				$since = $parsed;
			}
			$only = $input->getArgument('project');
			$summary = $this->reconciliation->run($since, self::ACTOR, is_string($only) && $only !== '' ? $only : null);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		if ((bool)$input->getOption('json')) {
			$output->writeln((string)json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
			return $summary['findings'] > 0 ? self::FAILURE : self::SUCCESS;
		}
		$output->writeln($summary['from'] === null
			? $this->l->t('No period without the app was found; legacy projects were not scanned (use --since).')
			: $this->l->t('Period checked: from %s to %s (UTC).', [gmdate('Y-m-d H:i', $summary['from']), gmdate('Y-m-d H:i', $summary['to'])]));
		foreach ($summary['iso'] as $code => $details) {
			$output->writeln($this->l->t('%s: fixed', [$code]));
			foreach ($details as $d) {
				$output->writeln('  - ' . $d);
			}
		}
		foreach ($summary['integrity'] as $code => $count) {
			$output->writeln($this->l->t('%1$s: %2$d integrity problems (see occ bimcde:integrity:verify %1$s)', [$code, $count]));
		}
		foreach ($summary['legacy'] as $code => $l) {
			$output->writeln($this->l->t('%1$s (legacy): %2$d files changed in the period, %3$d outside the team folders (read-only with the mask)', [$code, $l['total'], $l['outsideTeams']]));
			foreach ($l['changed'] as $c) {
				$output->writeln('  ' . ($c['teamArea'] ? '  ' : '! ') . $c['path'] . '  ' . gmdate('Y-m-d H:i', $c['mtime']));
			}
		}
		foreach ($summary['errors'] as $code => $msg) {
			$output->writeln('<error>' . $code . ': ' . $msg . '</error>');
		}
		$output->writeln($summary['findings'] === 0
			? $this->l->t('Nothing to review.')
			: $this->l->t('Review the items above, then run: occ bimcde:reconcile --ack'));
		return $summary['findings'] > 0 ? self::FAILURE : self::SUCCESS;
	}
}
