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
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:integrity:verify [obra] [--full]`: confere as cópias vigentes de cada contêiner (existência, tamanho e
 * SHA-256 contra o registro de decisões) e procura arquivos órfãos nas áreas controladas (R-02, R-09). Guarda o
 * resultado, audita, avisa os administradores e marca os contêineres afetados, como o job diário. Sai com 1 se
 * houver divergência.
 */
class IntegrityVerify extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly ProjectMapper $mapper,
		private readonly IntegrityService $integrity,
		private readonly IntegrityProblemText $texts,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:integrity:verify')
			->setDescription($this->l->t('Check the files of the controlled areas against the recorded checksums'))
			->addArgument('project', InputArgument::OPTIONAL, $this->l->t('Project code (default: every ISO project)'))
			->addOption('full', null, InputOption::VALUE_NONE, $this->l->t('Read and hash every file (the daily job reads a sample and what changed)'))
			->addOption('grace', null, InputOption::VALUE_REQUIRED, $this->l->t('Seconds: files changed more recently than this are left for the next run'), (string)IntegrityService::GRACE)
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Print the result as JSON'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$json = $input->getOption('json') === true;
		try {
			$code = $input->getArgument('project');
			$list = is_string($code) && $code !== ''
				? [$this->projects->getByCode($code)]
				: array_values(array_filter($this->mapper->findAll(), static fn (Project $p) => $p->getMode() === Project::MODE_ISO));
			$grace = max(0, (int)$input->getOption('grace'));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$exit = self::SUCCESS;
		$all = [];
		foreach ($list as $p) {
			if ($p->getMode() !== Project::MODE_ISO) {
				$output->writeln($this->l->t('%s: legacy project, nothing to verify.', [$p->getCode()]));
				continue;
			}
			try {
				$r = $this->integrity->run($p, $input->getOption('full') === true, self::ACTOR, $grace);
			} catch (Throwable $e) {
				$output->write($p->getCode() . ': ');
				$this->fail($output, $e);
				$exit = self::FAILURE;
				continue;
			}
			$all[$p->getCode()] = $r;
			if (!$r['ok']) {
				$exit = self::FAILURE;
			}
			if ($json) {
				continue;
			}
			if ($r['ok']) {
				$output->writeln($this->l->t('%1$s: OK (%2$d files, %3$d read)', [$p->getCode(), $r['files'], $r['hashed']]) . ($r['deferred'] > 0 ? ' ' . $this->l->n('%n file changed recently and was left for the next run.', '%n files changed recently and were left for the next run.', $r['deferred']) : ''));
				continue;
			}
			$output->writeln('<error>' . $this->l->n('%1$s: %n problem', '%1$s: %n problems', $r['problemCount'], [$p->getCode()]) . '</error>');
			foreach ($r['problems'] as $problem) {
				$output->writeln('  - ' . $this->texts->describe($problem));
			}
		}
		if ($json) {
			$output->writeln(json_encode($all, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
		}
		return $exit;
	}
}
