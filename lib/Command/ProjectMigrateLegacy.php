<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Service\LegacyService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:project:migrate-legacy`: copia (nunca move) os arquivos das equipes de uma obra
 * legada para a área Compartilhado de uma obra ISO, conferindo o sha256 (ADR-004).
 * Saída 1 se houver conflito ou falha.
 */
class ProjectMigrateLegacy extends Base {
	public function __construct(
		private readonly LegacyService $legacy,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:project:migrate-legacy')
			->setDescription($this->l->t('Copy the files of a legacy project into the Shared area of an ISO project (the source is never changed)'))
			->addArgument('legacy', InputArgument::REQUIRED, $this->l->t('Code of the legacy project'))
			->addArgument('target', InputArgument::REQUIRED, $this->l->t('Code of the ISO project that receives the copies (it must have the same teams)'))
			->addOption('execute', null, InputOption::VALUE_NONE, $this->l->t('Copy the files (without it, only show what would be copied)'))
			->addOption('report', null, InputOption::VALUE_REQUIRED, $this->l->t('Write a CSV report to this file on the server'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$execute = $input->getOption('execute') === true;
		try {
			$rows = $this->legacy->migrate((string)$input->getArgument('legacy'), (string)$input->getArgument('target'), $execute, self::ACTOR);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		$report = $input->getOption('report');
		if ($report !== null) {
			$fh = @fopen((string)$report, 'xb');
			if ($fh === false) {
				$output->writeln('<error>' . $this->l->t('Could not create the report file "%s" (it must not exist yet).', [(string)$report]) . '</error>');
				return self::FAILURE;
			}
			fputcsv($fh, ['status', 'team', 'source', 'target', 'size', 'sha256', 'state', 'revision'], ',', '"', '');
			foreach ($rows as $r) {
				$ok = in_array($r['status'], [LegacyService::STATUS_COPIED, LegacyService::STATUS_WOULD_COPY, LegacyService::STATUS_IDENTICAL], true);
				fputcsv($fh, [$r['status'], $r['team'] ?? '', self::csvSafe($r['source']), self::csvSafe($r['target'] ?? ''), $r['size'], $r['sha256'] ?? '', $ok ? 'shared' : '', $ok ? '1' : ''], ',', '"', '');
			}
			fclose($fh);
		}
		$bad = 0;
		foreach ($rows as $r) {
			if ($output->isVerbose() || !in_array($r['status'], [LegacyService::STATUS_COPIED, LegacyService::STATUS_IDENTICAL], true)) {
				$output->writeln(sprintf('  [%s] %s%s', $r['status'], $r['source'], $r['target'] !== null ? ' → ' . $r['target'] : ''));
			}
			if ($r['status'] === LegacyService::STATUS_CONFLICT || $r['status'] === LegacyService::STATUS_FAILED) {
				$bad++;
			}
		}
		$counts = array_count_values(array_column($rows, 'status'));
		ksort($counts);
		$output->writeln($this->l->t('Summary: %s', [implode(', ', array_map(static fn ($k, $v) => "$k=$v", array_keys($counts), $counts)) ?: '–']));
		if (!$execute) {
			$output->writeln($this->l->t('Dry run: nothing was changed.'));
		}
		return $bad > 0 ? self::FAILURE : self::SUCCESS;
	}

	/**
	 * Neutraliza fórmulas de planilha em nomes de arquivo (`=`, `+`, `-`, `@`, tab, CR no início),
	 * para que abrir o CSV no Excel ou no LibreOffice não execute nada (revisão N3 da fase 1, B5).
	 */
	public static function csvSafe(string $value): string {
		return $value !== '' && strpbrk($value[0], "=+-@\t\r") !== false ? "'" . $value : $value;
	}
}
