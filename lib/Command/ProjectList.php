<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\TeamMapper;
use OCP\IL10N;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/** `occ bimcde:project:list`: lista as obras. */
class ProjectList extends Base {
	public function __construct(
		private readonly ProjectMapper $projects,
		private readonly TeamMapper $teams,
		private readonly MemberMapper $members,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:project:list')
			->setDescription($this->l->t('List the projects'))
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Print JSON instead of a table'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$rows = [];
		foreach ($this->projects->findAll() as $p) {
			$rows[] = [
				'id' => $p->getId(),
				'code' => $p->getCode(),
				'name' => $p->getName(),
				'mode' => $p->getMode(),
				'status' => $p->getStatus(),
				'teams' => implode(',', array_map(static fn ($t) => $t->getCode(), $this->teams->findByProject($p->getId()))),
				'members' => count($this->members->findActiveByProject($p->getId())),
			];
		}
		if ($input->getOption('json') === true) {
			$output->writeln(json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
			return self::SUCCESS;
		}
		if ($rows === []) {
			$output->writeln($this->l->t('No projects.'));
			return self::SUCCESS;
		}
		(new Table($output))
			->setHeaders(['ID', $this->l->t('Code'), $this->l->t('Name'), $this->l->t('Mode'), $this->l->t('Status'), $this->l->t('Teams'), $this->l->t('Active participations')])
			->setRows(array_map('array_values', $rows))
			->render();
		return self::SUCCESS;
	}
}
