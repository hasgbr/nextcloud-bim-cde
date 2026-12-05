<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AclService;
use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** `occ bimcde:acl:set`: grava ou remove uma regra da máscara de uma obra legada. */
class AclSet extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly AclService $acl,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:acl:set')
			->setDescription($this->l->t('Set or remove a storage mask rule of a legacy project'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addArgument('subject', InputArgument::REQUIRED, $this->l->t('Who: team:<TEAM>, role:<role> or role:<role>@team:<TEAM>'))
			->addArgument('path', InputArgument::REQUIRED, $this->l->t('Folder relative to the project folder ("/" = the project folder)'))
			->addArgument('permissions', InputArgument::OPTIONAL, $this->l->t('Letters r (read), w (change), c (create), d (delete), or the words read and work'))
			->addOption('remove', null, InputOption::VALUE_NONE, $this->l->t('Remove the rule instead of setting it'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$subject = (string)$input->getArgument('subject');
		$path = (string)$input->getArgument('path');
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			if ($input->getOption('remove')) {
				$this->acl->removeRule($p, $subject, $path, self::ACTOR);
				$output->writeln($this->l->t('Rule removed.'));
				return self::SUCCESS;
			}
			$perm = $input->getArgument('permissions');
			if ($perm === null) {
				throw new ProjectException($this->l->t('Give the permissions or use --remove.'), ProjectException::INVALID);
			}
			$rule = $this->acl->setRule($p, $subject, $path, $this->acl->parsePermissions((string)$perm), self::ACTOR);
			$output->writeln($this->l->t('Rule saved: %1$s on "%2$s" = %3$s.', [$this->acl->subjectLabel($rule), ($rule->getPath() ?? '') === '' ? '/' : (string)$rule->getPath(), AclService::permissionLetters($rule->getPermissions())]));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
