<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\LegacyService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:project:import-legacy`: registra uma pasta existente como obra legada, sem mover
 * nem compartilhar nada (ADR-004).
 */
class ProjectImportLegacy extends Base {
	public function __construct(
		private readonly LegacyService $legacy,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:project:import-legacy')
			->setDescription($this->l->t('Register an existing folder as a legacy project, without moving or sharing anything'))
			->addArgument('owner', InputArgument::REQUIRED, $this->l->t('User that owns the folder'))
			->addArgument('path', InputArgument::REQUIRED, $this->l->t('Folder path in the files of the owner'))
			->addArgument('code', InputArgument::REQUIRED, $this->l->t('Project code (2 to 16 capital letters, digits or hyphens)'))
			->addOption('name', null, InputOption::VALUE_REQUIRED, $this->l->t('Project name (default: the folder name)'))
			->addOption('map', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, $this->l->t('Team folders as FOLDER=TEAM, separated by commas or repeated (default: subfolders named like team codes)'))
			->addOption('dry-run', null, InputOption::VALUE_NONE, $this->l->t('Only show what would be recorded'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$dryRun = $input->getOption('dry-run') === true;
		try {
			$r = $this->legacy->import(
				(string)$input->getArgument('owner'),
				(string)$input->getArgument('path'),
				(string)$input->getArgument('code'),
				$input->getOption('name') !== null ? (string)$input->getOption('name') : null,
				$this->parseMap((array)$input->getOption('map')),
				$dryRun,
				self::ACTOR,
			);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		foreach ($r['teams'] as $folder => $team) {
			$output->writeln('  ' . $this->l->t('Team %1$s: folder %2$s (write access for the team, read for the others)', [$team, (string)$folder]));
		}
		foreach ($r['ignored'] as $folder) {
			$output->writeln('  ' . $this->l->t('Ignored folder (read only for everyone): %s', [$folder]));
		}
		$project = $r['project'];
		if ($project === null) {
			$output->writeln($this->l->t('Dry run: nothing was changed.'));
		} else {
			$output->writeln($this->l->t('Legacy project %1$s registered (id %2$d). The existing shares were not changed. The storage mask is disabled: add the participations, check them with bimcde:access:check and then run bimcde:project:mask %1$s --enable.', [$project->getCode(), $project->getId()]));
		}
		return self::SUCCESS;
	}

	/**
	 * @param list<mixed> $values
	 * @return array<string, string>
	 * @throws ProjectException INVALID
	 */
	private function parseMap(array $values): array {
		$map = [];
		foreach ($values as $value) {
			foreach (explode(',', (string)$value) as $pair) {
				if (trim($pair) === '') {
					continue;
				}
				$parts = explode('=', $pair, 2);
				if (count($parts) !== 2 || trim($parts[0]) === '' || trim($parts[1]) === '') {
					throw new ProjectException($this->l->t('Invalid --map entry "%s". Use FOLDER=TEAM.', [$pair]), ProjectException::INVALID);
				}
				$map[trim($parts[0])] = trim($parts[1]);
			}
		}
		return $map;
	}
}
