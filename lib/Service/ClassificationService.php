<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Db\Classification;
use OCA\BimCde\Db\ClassificationMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Exception\ProjectException;
use OCP\IDBConnection;
use OCP\IL10N;
use Throwable;

/**
 * Tabela de classificação da obra (ISO-02: NBR ISO 12006-2 / NBR 15965). O conteúdo vem de um CSV
 * (`codigo;descricao`) que quem administra a obra fornece: o app não traz tabela alguma. A importação
 * **substitui** a tabela inteira, tudo ou nada: com qualquer linha inválida nada muda.
 */
class ClassificationService {
	public const MAX_BYTES = 2 * 1024 * 1024;
	public const MAX_ROWS = 20000;
	public const MAX_CODE = 64;
	public const MAX_DESCRIPTION = 255;
	public const SEARCH_MAX = 50;
	/** Quantos erros mostrar de uma vez. */
	private const MAX_ERRORS = 20;

	public function __construct(
		private readonly ClassificationMapper $items,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Substitui a tabela da obra pelo CSV.
	 *
	 * @return array{imported: int}
	 * @throws ProjectException INVALID com todos os problemas (até 20) e o número da linha de cada um
	 */
	public function import(Project $project, string $csv, string $actor): array {
		if (strlen($csv) > self::MAX_BYTES) {
			throw new ProjectException($this->l->t('The file is too large (limit: %d MB).', [self::MAX_BYTES / 1024 / 1024]), ProjectException::TOO_LARGE);
		}
		$rows = $this->parse($csv);
		$this->db->beginTransaction();
		try {
			$this->items->deleteByProject($project->getId());
			foreach ($rows as [$code, $description]) {
				$c = new Classification();
				$c->setProjectId($project->getId());
				$c->setCode($code);
				$c->setDescription($description);
				$this->items->insert($c);
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($project->getId(), $actor, 'classification.imported', 'project', (string)$project->getId(), ['items' => count($rows)]);
		return ['imported' => count($rows)];
	}

	/** @return list<Classification> */
	public function search(int $projectId, string $query, int $limit = self::SEARCH_MAX): array {
		return $this->items->search($projectId, mb_substr($query, 0, 100), max(1, min($limit, self::SEARCH_MAX)));
	}

	public function count(int $projectId): int {
		return $this->items->countByProject($projectId);
	}

	/** O código existe na tabela da obra? (uma obra sem tabela aceita qualquer código: ver `required`) */
	public function has(int $projectId, string $code): bool {
		return $this->items->exists($projectId, $code);
	}

	/**
	 * @return list<array{string, string}> pares (código, descrição), na ordem do arquivo
	 * @throws ProjectException
	 */
	private function parse(string $csv): array {
		$csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv) ?? $csv;
		if (preg_match('//u', $csv) !== 1) {
			throw new ProjectException($this->l->t('The file must be UTF-8 text.'), ProjectException::INVALID);
		}
		$lines = preg_split('/\r\n|\n|\r/', $csv) ?: [];
		$first = '';
		foreach ($lines as $line) {
			if (trim($line) !== '') {
				$first = $line;
				break;
			}
		}
		$sep = ';';
		foreach ([';', "\t", ','] as $candidate) {
			if (str_contains($first, $candidate)) {
				$sep = $candidate;
				break;
			}
		}
		$rows = [];
		$seen = [];
		$errors = [];
		$header = true;
		foreach ($lines as $n => $line) {
			if (trim($line) === '') {
				continue;
			}
			$cells = str_getcsv($line, $sep, '"', '');
			$code = trim((string)($cells[0] ?? ''));
			$description = trim((string)($cells[1] ?? ''));
			if ($header) {
				$header = false;
				if (in_array(mb_strtolower($code), ['code', 'codigo', 'código'], true)) {
					continue;
				}
			}
			$at = $n + 1;
			$problem = match (true) {
				$code === '' || $description === '' => $this->l->t('Line %d: code and description are required.', [$at]),
				mb_strlen($code) > self::MAX_CODE => $this->l->t('Line %d: the code has more than %d characters.', [$at, self::MAX_CODE]),
				mb_strlen($description) > self::MAX_DESCRIPTION => $this->l->t('Line %d: the description has more than %d characters.', [$at, self::MAX_DESCRIPTION]),
				preg_match('/[\x00-\x1F\x7F]/', $code . $description) === 1 => $this->l->t('Line %d: control characters are not allowed.', [$at]),
				isset($seen[mb_strtolower($code)]) => $this->l->t('Line %1$d: the code "%2$s" is repeated (first at line %3$d).', [$at, $code, $seen[mb_strtolower($code)] ?? 0]),
				default => null,
			};
			if ($problem !== null) {
				$errors[] = $problem;
				if (count($errors) >= self::MAX_ERRORS) {
					break;
				}
				continue;
			}
			$seen[mb_strtolower($code)] = $at;
			$rows[] = [$code, $description];
			if (count($rows) > self::MAX_ROWS) {
				throw new ProjectException($this->l->t('The table has more than %d items.', [self::MAX_ROWS]), ProjectException::TOO_LARGE);
			}
		}
		if ($errors !== []) {
			throw new ProjectException(implode("\n", $errors), ProjectException::INVALID);
		}
		if ($rows === []) {
			throw new ProjectException($this->l->t('The file has no items.'), ProjectException::INVALID);
		}
		return $rows;
	}
}
