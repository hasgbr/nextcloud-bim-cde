<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Command;

use OCA\BimCde\Audit\AuditExport;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Service\AuditService;
use OCA\BimCde\Service\ProjectService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IL10N;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `occ bimcde:audit:export <obra> --output=arquivo`: exporta a trilha de auditoria da obra, assinada, sem o limite
 * de registros da API. Guarde o arquivo fora do servidor: é ele que prova que o fim da cadeia não foi apagado.
 */
class AuditExportCommand extends Base {
	public function __construct(
		private readonly ProjectService $projects,
		private readonly AuditExport $export,
		private readonly AuditService $audit,
		private readonly ITimeFactory $time,
		IL10N $l,
	) {
		parent::__construct($l);
	}

	protected function configure(): void {
		$this->setName('bimcde:audit:export')
			->setDescription($this->l->t('Export the signed audit trail of a project (JSON)'))
			->addArgument('project', InputArgument::REQUIRED, $this->l->t('Project code'))
			->addOption('output', 'o', InputOption::VALUE_REQUIRED, $this->l->t('File to write (it must not exist)'));
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$path = $input->getOption('output');
			if (!is_string($path) || $path === '') {
				throw new ProjectException($this->l->t('Give the file to write with --output.'), ProjectException::INVALID);
			}
			$p = $this->projects->getByCode((string)$input->getArgument('project'));
			$doc = $this->export->build($p, self::ACTOR, $this->time->getTime(), 0);
			$old = umask(0o077);
			try {
				// 'x': cria só se não existir (sem corrida entre conferir e gravar, e sem seguir link simbólico)
				$fh = @fopen($path, 'x');
				if ($fh === false) {
					throw new ProjectException(file_exists($path) ? $this->l->t('The file already exists: %s', [$path]) : $this->l->t('Could not write the file: %s', [$path]), file_exists($path) ? ProjectException::CONFLICT : ProjectException::INVALID);
				}
				$written = fwrite($fh, json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
				fclose($fh);
			} finally {
				umask($old);
			}
			if ($written === false) {
				throw new ProjectException($this->l->t('Could not write the file: %s', [$path]), ProjectException::INVALID);
			}
			$this->audit->log($p->getId(), self::ACTOR, 'audit.exported', 'project', (string)$p->getId(), ['records' => $doc['count'], 'via' => 'occ']);
			$output->writeln($this->l->t('%1$d records written to %2$s. Keep a copy outside this server.', [$doc['count'], $path]));
		} catch (Throwable $e) {
			return $this->fail($output, $e);
		}
		return self::SUCCESS;
	}
}
