<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\IntegrityProblemText;
use OCA\BimCde\Service\IntegrityService;
use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\RepairService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:consistency:check [obra]`: só leitura. Junta o que `bimcde:repair --dry-run` faria (pastas, grupos,
 * shares, membros) com a existência e o tamanho das cópias vigentes e os órfãos das áreas controladas, **sem ler o
 * conteúdo dos arquivos** (para isso, `bimcde:integrity:verify`) e **sem janela de graça** (é um diagnóstico pedido
 * por quem opera; só aprovações e publicações em andamento são puladas). Não grava resultado, auditoria nem notificação.
 * Sai com 1 se houver qualquer divergência.
 */
class ConsistencyCheck extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly ProjectMapper $mapper,
		private readonly RepairService $repair,
		private readonly IntegrityService $integrity,
		private readonly IntegrityProblemText $texts,
		private readonly ITimeFactory $time,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:consistency:check')
			->setDescription($this->l->t('Read-only check of database, folders, shares, groups and files of the projects'))
			->addArgument('project', InputArgument::OPTIONAL, $this->l->t('Project code (default: every ISO project)'))
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Print the result as JSON'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$json = $input->getOption('json') === true;
		try {
			$code = $input->getArgument('project');
			$list = is_string($code) && $code !== ''
				? [$this->projects->getByCode($code)]
				: array_values(array_filter($this->mapper->findAll(), static fn (Project $p) => $p->getMode() === Project::MODE_ISO));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$exit = self::SUCCESS;
		$all = [];
		foreach ($list as $p) {
			if ($p->getMode() !== Project::MODE_ISO) {
				continue;
			}
			$lines = [];
			try {
				foreach ($this->repair->repair($p, true, false, self::ACTOR) as $f) {
					$lines[] = ['source' => 'repair', 'check' => $f['check'], 'detail' => $f['detail']];
				}
				$r = $this->integrity->verify($p, false, PHP_INT_MAX, $this->time->getTime(), 0, false);
				foreach ($r['problems'] as $problem) {
					$lines[] = ['source' => 'files', 'check' => (string)$problem['code'], 'detail' => $this->texts->describe($problem)];
				}
			} catch (Throwable $e) {
				$output->write($p->getCode() . ': ');
				$this->fail($output, $e);
				$exit = self::FAILURE;
				continue;
			}
			$all[$p->getCode()] = $lines;
			if ($lines !== []) {
				$exit = self::FAILURE;
			}
			if ($json) {
				continue;
			}
			if ($lines === []) {
				$output->writeln($this->l->t('%s: OK', [$p->getCode()]));
				continue;
			}
			$output->writeln('<error>' . $p->getCode() . ':</error>');
			foreach ($lines as $line) {
				$output->writeln('  - ' . $line['detail']);
			}
		}
		if ($json) {
			$output->writeln(json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
		}
		return $exit;
	}
}
