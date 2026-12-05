<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\AclService;
use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/** `occ bimcde:acl:list`: regras da máscara de uma obra e se ela está ligada. */
class AclList extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly AclService $acl,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:acl:list')
			->setDescription($this->l->t('List the storage mask rules of a project'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Output as JSON'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			$rows = [];
			foreach ($this->acl->rules($p) as $r) {
				$rows[] = [
					'subject' => $this->acl->subjectLabel($r),
					'path' => ($r->getPath() ?? '') === '' ? '/' : (string)$r->getPath(),
					'permissions' => AclService::permissionLetters($r->getPermissions()),
				];
			}
			if ($input->getOption('json')) {
				$output->writeln((string)json_encode(['project' => $p->getCode(), 'mask' => $this->acl->isEnabled($p), 'rules' => $rows], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
				return self::SUCCESS;
			}
			$output->writeln($this->acl->isEnabled($p)
				? $this->l->t('Storage mask of %s: enabled.', [$p->getCode()])
				: $this->l->t('Storage mask of %s: disabled.', [$p->getCode()]));
			$output->writeln($this->l->t('Without a matching rule, a path is read-only.'));
			$t = new Table($output);
			$t->setHeaders([$this->l->t('Subject'), $this->l->t('Path'), $this->l->t('Permissions')]);
			$t->setRows(array_map('array_values', $rows));
			$t->render();
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
