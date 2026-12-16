<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\Member;
use OCA\BimCde\Db\MemberMapper;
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

/**
 * `occ bimcde:member:remove`: encerra uma participação (o registro é mantido, com data e motivo).
 * Se o usuário ou grupo tiver mais de uma participação na obra, `--role`/`--team` escolhem qual.
 * `--reason` é obrigatório, e a última participação de administrador da obra não pode ser
 * encerrada (as mesmas travas da interface e da API, em `MemberService::end`).
 */
class MemberRemove extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly MemberService $service,
		private readonly MemberMapper $members,
		private readonly TeamMapper $teams,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:member:remove')
			->setDescription($this->l->t('End a participation in a project (the record is kept)'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addArgument('principal', InputArgument::REQUIRED, $this->l->t('User id, or group:<group id>'))
			->addOption('role', null, InputOption::VALUE_REQUIRED, $this->l->t('Only the participation with this role'))
			->addOption('team', null, InputOption::VALUE_REQUIRED, $this->l->t('Only the participation in this team'))
			->addOption('reason', null, InputOption::VALUE_REQUIRED, $this->l->t('Reason (required; kept in the record and in the audit trail)'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			[$type, $id] = $this->parsePrincipal((string)$input->getArgument('principal'));
			$role = $input->getOption('role') !== null ? $this->parseRole((string)$input->getOption('role'))->value : null;
			$teamId = null;
			if ($input->getOption('team') !== null) {
				try {
					$teamId = $this->teams->findByProjectAndCode($p->getId(), (string)$input->getOption('team'))->getId();
				} catch (DoesNotExistException $e) {
					throw new ProjectException($this->l->t('Team not found.'), ProjectException::NOT_FOUND, $e);
				}
			}
			$found = array_values(array_filter(
				$this->members->findActiveByProject($p->getId()),
				static fn (Member $m) => $m->getPrincipalType() === $type && $m->getPrincipalId() === $id
					&& ($role === null || $m->getRole() === $role)
					&& ($teamId === null || $m->getTeamId() === $teamId),
			));
			if ($found === []) {
				throw new ProjectException($this->l->t('Participation not found.'), ProjectException::NOT_FOUND);
			}
			if (count($found) > 1) {
				throw new ProjectException($this->l->t('There is more than one participation. Choose one with --role and --team: %s', [
					implode('; ', array_map(static fn (Member $m) => $m->getRole() . ($m->getTeamId() !== null ? ' #' . $m->getTeamId() : ''), $found)),
				]), ProjectException::INVALID);
			}
			$reason = trim((string)($input->getOption('reason') ?? ''));
			if ($reason === '') {
				throw new ProjectException($this->l->t('Enter the reason for ending the participation with --reason.'), ProjectException::INVALID);
			}
			$m = $this->service->end($found[0]->getId(), self::ACTOR, $reason);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$output->writeln($this->l->t('Participation %1$d ended (%2$s:%3$s, %4$s).', [$m->getId(), $type, $id, $m->getRole()]));
		return self::SUCCESS;
	}
}
