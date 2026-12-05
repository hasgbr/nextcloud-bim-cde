<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Model\Permission;
use OCA\BimCde\Service\AccessCheckService;
use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:access:check`: o que um usuário pode fazer num caminho da obra, e por quê.
 * A permissão efetiva vem do Nextcloud; o resto explica a origem (ver AccessCheckService).
 */
class AccessCheck extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly AccessCheckService $checker,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:access:check')
			->setDescription($this->l->t('Explain the permissions of a user on a path of a project'))
			->addArgument('user', InputArgument::REQUIRED, $this->l->t('User id'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addArgument('path', InputArgument::OPTIONAL, $this->l->t('Path inside the project folder (e.g. Obra/01_COMPARTILHADO/ELE)'), '')
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Print JSON instead of text'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			$r = $this->checker->explain((string)$input->getArgument('user'), $p, (string)$input->getArgument('path'));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		if ($input->getOption('json') === true) {
			$output->writeln(json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
			return self::SUCCESS;
		}
		$dir = $r['is_dir'] || !$r['exists'];
		$none = '–';
		$output->writeln($this->l->t('Path: %s', [$p->getCode() . '/' . $r['path']]) . ($r['exists'] ? '' : ' (' . $this->l->t('does not exist') . ')'));
		$output->writeln($this->l->t('Roles: %s', [$r['memberships'] === [] ? $none : implode(', ', $r['memberships'])]));
		$output->writeln($this->l->t('Managed groups: %s', [$r['groups'] === [] ? $none : implode(', ', $r['groups'])]));
		$output->writeln($this->l->t('Layer 1 (native shares covering the path):'));
		if ($r['shares'] === []) {
			$output->writeln('  ' . $none);
		}
		foreach ($r['shares'] as $s) {
			$output->writeln(sprintf('  %s %s%s → %s [%s] %s', $s['member'] ? '✔' : '✘', $s['kind'], $s['team'] !== null ? ' ' . $s['team'] : '', $s['group'], Permission::toDav($s['permissions'], true),
				$s['member'] ? $this->l->t('(the user is in the group)') : $this->l->t('(the user is not in the group)')));
		}
		if ($r['effective'] === null) {
			$output->writeln($this->l->t('Effective permissions (Nextcloud): no access'));
		} else {
			$output->writeln($this->l->t('Effective permissions (Nextcloud): %1$s, seen by the user at %2$s', [Permission::toDav($r['effective'], $dir), (string)$r['user_path']]));
		}
		$output->writeln($this->l->t('Layer 2 (fine rules): %1$s%2$s – inactive until step 1.6', [Permission::toDav($r['layer2'], $dir), $r['structural'] ? ' (' . $this->l->t('structural folder') . ')' : '']));
		return self::SUCCESS;
	}
}
