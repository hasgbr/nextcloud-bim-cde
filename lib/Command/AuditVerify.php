<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use JsonException;
use OCA\BimCde\Audit\AuditChainVerifier;
use OCA\BimCde\Audit\AuditExport;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AuditProblemText;
use OCA\BimCde\Service\ProjectService;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:audit:verify [obra] [--file=arquivo]`: confere a cadeia de selos da trilha de auditoria (ISO-16, R-02).
 * Sem `--file`, confere o banco (todas as cadeias ou a da obra). Com `--file`, confere uma exportação assinada
 * (`bimcde:audit:export`) e se o banco ainda tem os mesmos registros. Sai com 1 se houver qualquer problema.
 */
class AuditVerify extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly AuditChainVerifier $verifier,
		private readonly AuditExport $export,
		private readonly AuditProblemText $texts,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:audit:verify')
			->setDescription($this->l->t('Check the integrity of the audit trail (hash chain)'))
			->addArgument('project', InputArgument::OPTIONAL, $this->l->t('Project code (default: every chain)'))
			->addOption('file', null, InputOption::VALUE_REQUIRED, $this->l->t('Check a signed export file (and compare it with the database) instead of only the database'))
			->addOption('json', null, InputOption::VALUE_NONE, $this->l->t('Print the result as JSON'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$json = $input->getOption('json') === true;
		try {
			$file = $input->getOption('file');
			if (is_string($file) && $file !== '') {
				return $this->verifyFile($file, $output, $json);
			}
			$code = $input->getArgument('project');
			$projectId = is_string($code) && $code !== '' ? $this->projects->getByCode($code)->getId() : null;
			$r = $this->verifier->verify($projectId);
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		if ($json) {
			$output->writeln(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
			return $r['ok'] ? self::SUCCESS : self::FAILURE;
		}
		foreach ($r['chains'] as $c) {
			$label = $c['chain'] === 0 ? $this->l->t('Entries without a project') : $this->l->t('Project #%d', [$c['chain']]);
			if ($c['ok']) {
				$output->writeln($this->l->t('%1$s: %2$d records, chain intact.', [$label, $c['entries']]));
				continue;
			}
			$output->writeln('<error>' . $this->l->t('%1$s: %2$d records, %3$d problem(s).', [$label, $c['entries'], $c['problemCount']]) . '</error>');
			foreach ($c['problems'] as $p) {
				$output->writeln('  - ' . $this->texts->problem($p['code'], $p['seq']));
			}
		}
		if ($r['strays'] > 0) {
			$output->writeln('<error>' . $this->l->n('%n record is outside its chain (invalid chain or sequence number).', '%n records are outside their chain (invalid chain or sequence number).', $r['strays']) . '</error>');
		}
		if ($r['unsealed'] > 0) {
			$output->writeln('<error>' . $this->l->n('%n record has no seal (it was inserted outside the app).', '%n records have no seal (they were inserted outside the app).', $r['unsealed']) . '</error>');
		}
		$output->writeln($r['ok'] ? $this->l->t('Audit trail intact.') : '<error>' . $this->l->t('Audit trail NOT intact.') . '</error>');
		return $r['ok'] ? self::SUCCESS : self::FAILURE;
	}

	private function verifyFile(string $path, OutputInterface $output, bool $json): int {
		if (!is_file($path) || !is_readable($path)) {
			throw new ProjectException($this->l->t('File not found or not readable: %s', [$path]), ProjectException::NOT_FOUND);
		}
		try {
			$doc = json_decode((string)file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			throw new ProjectException($this->l->t('The file is not a valid audit export.'), ProjectException::INVALID);
		}
		if (!is_array($doc)) {
			throw new ProjectException($this->l->t('The file is not a valid audit export.'), ProjectException::INVALID);
		}
		$r = $this->export->verifyDocument($doc);
		if ($json) {
			$output->writeln(json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
			return $r['ok'] ? self::SUCCESS : self::FAILURE;
		}
		if ($r['ok']) {
			$output->writeln($this->l->t('Export of project %1$s: %2$d records, seal and chain intact, and the database still has them.', [$r['project'], $r['count']]));
			return self::SUCCESS;
		}
		$output->writeln('<error>' . $this->l->t('Export of project %s is NOT intact:', [$r['project']]) . '</error>');
		foreach ($r['problems'] as $p) {
			$output->writeln('  - ' . $this->texts->documentProblem($p));
		}
		return self::FAILURE;
	}
}
