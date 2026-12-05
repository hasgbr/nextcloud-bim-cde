<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** `occ bimcde:team:add`: cria uma equipe de tarefa (WIP, pastas por área, grupo e share). */
class TeamAdd extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:team:add')
			->setDescription($this->l->t('Add a task team to a project'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addArgument('team', InputArgument::REQUIRED, $this->l->t('Team code (e.g. ELE)'))
			->addArgument('name', InputArgument::REQUIRED, $this->l->t('Team name'))
			->addOption('organization', null, InputOption::VALUE_REQUIRED, $this->l->t('Organization (company) of the team'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			$t = $this->projects->addTeam(
				$p->getId(),
				(string)$input->getArgument('team'),
				(string)$input->getArgument('name'),
				self::ACTOR,
				$input->getOption('organization') !== null ? (string)$input->getOption('organization') : null,
			);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$output->writeln($this->l->t('Team %1$s added to project %2$s.', [$t->getCode(), $p->getCode()]));
		return self::SUCCESS;
	}
}
