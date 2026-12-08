<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\AppSetup;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:setup`: a configuração inicial em um comando. Sem opções só mostra a situação e cria a
 * conta de serviço se ela não existir; o resto é opt-in. Pode ser repetido sem prejuízo.
 */
class Setup extends Base {
	public function __construct(
		private readonly AppSetup $setup,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:setup')
			->setDescription($this->l->t('Show the initial setup status and create the service account if it does not exist'))
			->addOption('adopt-account', null, InputOption::VALUE_NONE, $this->l->t('Also protect the service account when it already exists (removes its password and blocks its login)'))
			->addOption('creators', null, InputOption::VALUE_REQUIRED, $this->l->t('Comma-separated group ids allowed to create projects (replaces the current list)'))
			->addOption('retention', null, InputOption::VALUE_NONE, $this->l->t('Set the trash bin and versions retention to the recommended range when it is unsafe'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$status = $this->setup->status();
			$uid = $status['serviceAccount']['uid'];

			if ($status['serviceAccount']['state'] !== 'ok') {
				if ($status['serviceAccount']['detail'] === 'not_local') {
					$output->writeln('<error>' . $this->l->t('The service account "%s" must be a local account.', [$uid]) . '</error>');
					return self::FAILURE;
				}
				if ($status['serviceAccount']['canCreate'] || (bool)$input->getOption('adopt-account')) {
					$what = $this->setup->provisionAccount(self::ACTOR, (bool)$input->getOption('adopt-account'));
					$output->writeln($what === 'created'
						? $this->l->t('Service account "%s" created and protected.', [$uid])
						: $this->l->t('Service account "%s" protected.', [$uid]));
				} else {
					$output->writeln('<comment>' . $this->l->t('The service account "%s" already exists. To protect it (removes its password and blocks its login) run again with --adopt-account.', [$uid]) . '</comment>');
				}
			} else {
				$output->writeln($this->l->t('Service account "%s": protected.', [$uid]));
			}

			$creators = $input->getOption('creators');
			if (is_string($creators)) {
				$saved = $this->setup->setCreators($creators === '' ? [] : explode(',', $creators), self::ACTOR);
				$output->writeln($saved === []
					? $this->l->t('Project creators: only Nextcloud administrators.')
					: $this->l->t('Project creators: Nextcloud administrators and the groups %s.', [implode(', ', $saved)]));
			}

			if ((bool)$input->getOption('retention')) {
				$changed = $this->setup->applyRetention(self::ACTOR);
				$output->writeln($changed === []
					? $this->l->t('Retention already safe; nothing changed.')
					: $this->l->t('Retention set to "%s": %s.', [AppSetup::RECOMMENDED_RETENTION, implode(', ', $changed)]));
			}

			$after = $this->setup->status();
			if ($after['retention']['state'] !== 'ok') {
				$output->writeln('<comment>' . $this->l->t('Trash bin and versions retention are unsafe (%s). Run again with --retention to set "%s".', [implode('; ', $after['retention']['values']), AppSetup::RECOMMENDED_RETENTION]) . '</comment>');
			}
			if ($after['creators']['groups'] === []) {
				$output->writeln($this->l->t('Only Nextcloud administrators can create projects. Use --creators=<group>[,<group>] to allow a group.'));
			}
			$output->writeln($after['ready'] ? $this->l->t('Setup complete.') : $this->l->t('Setup incomplete: see the notes above and Administration › Overview.'));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
