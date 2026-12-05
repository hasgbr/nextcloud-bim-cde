<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\MemberService;
use OCA\BimCde\Service\ProjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** `occ bimcde:member:add`: adiciona uma participação (usuário ou grupo, papel e equipe). */
class MemberAdd extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly MemberService $members,
		private readonly TeamMapper $teams,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:member:add')
			->setDescription($this->l->t('Add a user or a group to a project with a role'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addArgument('principal', InputArgument::REQUIRED, $this->l->t('User id, or group:<group id>'))
			->addArgument('role', InputArgument::REQUIRED, $this->l->t('Role: %s', [implode(', ', self::roleCodes())]))
			->addOption('team', null, InputOption::VALUE_REQUIRED, $this->l->t('Team code (required for team_lead and team_member)'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			[$type, $id] = $this->parsePrincipal((string)$input->getArgument('principal'));
			$role = $this->parseRole((string)$input->getArgument('role'));
			$teamId = null;
			$teamCode = $input->getOption('team');
			if ($teamCode !== null) {
				try {
					$teamId = $this->teams->findByProjectAndCode($p->getId(), (string)$teamCode)->getId();
				} catch (DoesNotExistException $e) {
					throw new ProjectException($this->l->t('Team not found.'), ProjectException::NOT_FOUND, $e);
				}
			}
			$m = $this->members->add($p->getId(), $type, $id, $role, $teamId, self::ACTOR);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$output->writeln($this->l->t('Participation %1$d added: %2$s:%3$s as %4$s in project %5$s.', [$m->getId(), $type, $id, $role->value, $p->getCode()]));
		return self::SUCCESS;
	}
}
