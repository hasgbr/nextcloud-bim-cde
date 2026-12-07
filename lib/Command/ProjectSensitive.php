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
use OCA\BimCde\Service\SensitiveProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:project:sensitive`: mostra, liga ou desliga o modo "obra sensível" (ISO-16):
 * bloqueia links públicos, e-mail e compartilhamento federado dentro da pasta da obra.
 * Ao ligar, avisa que links já existentes não são removidos automaticamente.
 */
class ProjectSensitive extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly SensitiveProjectService $sensitive,
		private readonly AclService $acl,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:project:sensitive')
			->setDescription($this->l->t('Show, enable or disable the sensitive mode of a project (no public, e-mail or federated shares)'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addOption('enable', null, InputOption::VALUE_NONE, $this->l->t('Enable: new public links, e-mail and federated shares are refused'))
			->addOption('disable', null, InputOption::VALUE_NONE, $this->l->t('Disable the sensitive mode'))
			->addOption('audit-reads', null, InputOption::VALUE_NONE, $this->l->t('Record file reads of this project in the audit trail (sensitive projects only; costs one lookup per file read on the server)'))
			->addOption('no-audit-reads', null, InputOption::VALUE_NONE, $this->l->t('Stop recording file reads'));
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
				$p = $this->sensitive->setSensitive($p, $enable, self::ACTOR);
			}
			$auditOn = (bool)$input->getOption('audit-reads');
			$auditOff = (bool)$input->getOption('no-audit-reads');
			if ($auditOn && $auditOff) {
				throw new ProjectException($this->l->t('Use either --audit-reads or --no-audit-reads.'), ProjectException::INVALID);
			}
			if ($auditOn || $auditOff) {
				$p = $this->sensitive->setAuditReads($p, $auditOn, self::ACTOR);
			}
			$on = $this->sensitive->isSensitive($p);
			$output->writeln($on
				? $this->l->t('Sensitive mode of %s: enabled.', [$p->getCode()])
				: $this->l->t('Sensitive mode of %s: disabled.', [$p->getCode()]));
			$output->writeln($this->sensitive->isAuditingReads($p)
				? $this->l->t('Read auditing of %s: enabled.', [$p->getCode()])
				: $this->l->t('Read auditing of %s: disabled.', [$p->getCode()]));
			if ($on) {
				$existing = $this->acl->unmaskedShares($p);
				if ($existing !== []) {
					$output->writeln('<comment>' . $this->l->t('Shares that already exist are not removed and can no longer be edited, only deleted. Review them:') . '</comment>');
					foreach ($existing as $s) {
						$output->writeln(sprintf('  #%s %s %s → %s %s', $s['id'], $s['type'], $s['by'], $s['with'] === '' ? '-' : $s['with'], $s['path']));
					}
				}
			}
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
