<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** `occ bimcde:member:list`: participações de uma obra. */
class MemberList extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly MemberMapper $members,
		private readonly TeamMapper $teams,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:member:list')
			->setDescription($this->l->t('List the participations of a project'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addOption('all', null, InputOption::VALUE_NONE, $this->l->t('Also show ended participations'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$teams = [];
		foreach ($this->teams->findByProject($p->getId()) as $t) {
			$teams[$t->getId()] = $t->getCode();
		}
		$all = $input->getOption('all') === true;
		$list = $all ? $this->members->findByProject($p->getId()) : $this->members->findActiveByProject($p->getId());
		$rows = [];
		foreach ($list as $m) {
			$ended = $m->getEndedAt();
			$rows[] = [
				$m->getId(),
				$m->getPrincipalType() . ':' . $m->getPrincipalId(),
				$m->getRole(),
				$m->getTeamId() !== null ? ($teams[$m->getTeamId()] ?? '#' . $m->getTeamId()) : '',
				date('Y-m-d H:i', $m->getAddedAt()),
				$ended !== null ? date('Y-m-d H:i', $ended) . ' (' . (string)$m->getEndReason() . ')' : '',
			];
		}
		if ($rows === []) {
			$output->writeln($this->l->t('No participations.'));
			return self::SUCCESS;
		}
		(new Table($output))
			->setHeaders(['ID', $this->l->t('Member'), $this->l->t('Role'), $this->l->t('Team'), $this->l->t('Added'), $this->l->t('Ended')])
			->setRows($rows)
			->render();
		return self::SUCCESS;
	}
}
