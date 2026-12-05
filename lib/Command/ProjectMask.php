<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\MemberMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AclService;
use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:project:mask`: mostra, liga ou desliga a máscara de storage de uma obra legada
 * (camada 2, ADR-001). Ao ligar, avisa quantas participações existem e lista os links e
 * reshares que a máscara não alcança (ADR-001, achado 3).
 */
class ProjectMask extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly AclService $acl,
		private readonly MemberMapper $members,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:project:mask')
			->setDescription($this->l->t('Show, enable or disable the storage mask of a legacy project'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addOption('enable', null, InputOption::VALUE_NONE, $this->l->t('Enable the mask: from the next request on, only the project rules allow writing'))
			->addOption('disable', null, InputOption::VALUE_NONE, $this->l->t('Disable the mask: the permissions of the existing shares apply again'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$enable = (bool)$input->getOption('enable');
		$disable = (bool)$input->getOption('disable');
		try {
			if ($enable && $disable) {
				throw new ProjectException($this->l->t('Use either --enable or --disable.'), ProjectException::INVALID);
			}
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			if ($enable || $disable) {
				$p = $this->acl->setEnabled($p, $enable, self::ACTOR);
			}
			$on = $this->acl->isEnabled($p);
			$output->writeln($on
				? $this->l->t('Storage mask of %s: enabled.', [$p->getCode()])
				: $this->l->t('Storage mask of %s: disabled.', [$p->getCode()]));
			if (!$on) {
				return self::SUCCESS;
			}
			$active = count($this->members->findActiveByProject($p->getId()));
			$output->writeln($this->l->t('Active participations: %d. Whoever receives the shares of this folder without a participation can only read.', [$active]));
			$unmasked = $this->acl->unmaskedShares($p);
			if ($unmasked !== []) {
				$output->writeln('<comment>' . $this->l->t('Shares the mask does not reach (public links, e-mail, federated and re-shares keep the permissions they had when created). Review them:') . '</comment>');
				foreach ($unmasked as $s) {
					$output->writeln(sprintf('  #%s %s %s → %s %s (%s)', $s['id'], $s['type'], $s['by'], $s['with'] === '' ? '-' : $s['with'], $s['path'], AclService::permissionLetters($s['permissions'])));
				}
			}
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
