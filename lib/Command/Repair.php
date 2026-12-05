<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\RepairService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:repair`: reconcilia pastas, grupos, shares e membros com o banco (RepairService).
 * Saída 1 se alguma obra tiver erro que o reparo não resolve.
 */
class Repair extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly ProjectMapper $mapper,
		private readonly RepairService $repair,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:repair')
			->setDescription($this->l->t('Check and repair folders, groups, shares and group members of the projects'))
			->addArgument('project', InputArgument::OPTIONAL, $this->l->t('Project code (default: all active ISO projects)'))
			->addOption('dry-run', null, InputOption::VALUE_NONE, $this->l->t('Only show what would be changed'))
			->addOption('fix-mounts', null, InputOption::VALUE_NONE, $this->l->t('Also move mounts that members moved or renamed back to the standard place'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$dryRun = $input->getOption('dry-run') === true;
		try {
			$code = $input->getArgument('project');
			$list = $code !== null
				? [$this->projects->getByCode((string)$code)]
				: array_values(array_filter($this->mapper->findAll(), static fn (Project $p) => $p->getStatus() === Project::STATUS_ACTIVE && $p->getMode() === Project::MODE_ISO));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$exit = self::SUCCESS;
		foreach ($list as $p) {
			if ($p->getMode() !== Project::MODE_ISO) {
				$output->writeln($this->l->t('%s: legacy project, nothing to repair.', [$p->getCode()]));
				continue;
			}
			try {
				$findings = $this->repair->repair($p, $dryRun, $input->getOption('fix-mounts') === true, self::ACTOR);
			} catch (Throwable $e) {
				$output->write($p->getCode() . ': ');
				$this->fail($output, $e);
				$exit = self::FAILURE;
				continue;
			}
			if ($findings === []) {
				$output->writeln($this->l->t('%s: OK', [$p->getCode()]));
				continue;
			}
			$output->writeln($p->getCode() . ':');
			foreach ($findings as $f) {
				$tag = match ($f['status']) {
					RepairService::FIXED => $this->l->t('fixed'),
					RepairService::WOULD_FIX => $this->l->t('would fix'),
					RepairService::WARNING => $this->l->t('warning'),
					default => $this->l->t('error'),
				};
				$output->writeln(sprintf('  [%s] %s', $tag, $f['detail']));
				if ($f['status'] === RepairService::ERROR) {
					$exit = self::FAILURE;
				}
			}
		}
		if ($dryRun) {
			$output->writeln($this->l->t('Dry run: nothing was changed.'));
		}
		return $exit;
	}
}
