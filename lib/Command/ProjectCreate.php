<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\TemplateService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** `occ bimcde:project:create`: cria uma obra ISO (pastas, grupos e shares nativos). */
class ProjectCreate extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly TemplateService $templates,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:project:create')
			->setDescription($this->l->t('Create a project with the ISO 19650 folder structure, groups and shares'))
			->addArgument('code', InputArgument::REQUIRED, $this->l->t('Project code (2 to 16 capital letters, digits or hyphens)'))
			->addArgument('name', InputArgument::REQUIRED, $this->l->t('Project name'))
			->addOption('template', null, InputOption::VALUE_REQUIRED, $this->l->t('Structure template: %s', [implode(', ', $this->templates->ids())]), TemplateService::DEFAULT_ID)
			->addOption('description', null, InputOption::VALUE_REQUIRED, $this->l->t('Project description'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->create(
				(string)$input->getArgument('code'),
				(string)$input->getArgument('name'),
				(string)$input->getOption('template'),
				self::ACTOR,
				$input->getOption('description') !== null ? (string)$input->getOption('description') : null,
			);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$output->writeln($this->l->t('Project %1$s created (id %2$d) in the folder %3$s of the service account.', [$p->getCode(), $p->getId(), (string)$p->getRootPath()]));
		return self::SUCCESS;
	}
}
