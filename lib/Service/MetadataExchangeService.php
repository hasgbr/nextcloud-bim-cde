<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OCA\BimCde\AppInfo\Application;
use OCA\BimCde\Db\Container;
use OCA\BimCde\Db\ContainerMapper;
use OCA\BimCde\Db\ContainerRevision;
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\RevisionState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Spreadsheet\Csv;
use OCA\BimCde\Spreadsheet\Xlsx;
use OCA\BimCde\Workflow\StateFormatter;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\File;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\L10N\IFactory;
use Throwable;

/**
 * Troca de metadados entre CDEs por arquivo (etapa 5.9; ABNT PR 1015 §7, ISO-15): o registro de documentos
 * da obra em CSV ou XLSX e a importação de metadados editados fora do app.
 *
 * **Exportação** (quem vê o contêiner, como na lista de contêineres): ID, título, descrição, equipe, estado,
 * revisão, adequação, classificação, datas, tamanho, `sha256` e caminho do arquivo em vigor. Os códigos de
 * estado e revisão saem no **idioma dos documentos da obra** (`settings.document_language`, ou o do modelo
 * da obra), para o mesmo registro não sair com letras diferentes conforme quem o gera (R-26).
 *
 * **Importação** (só o administrador da obra): atualiza **título, descrição, adequação e classificação** dos
 * contêineres que já existem, identificados pelo ID; as colunas que não estão no arquivo ficam como estão e uma
 * célula vazia limpa o campo. Não cria contêineres, não muda estado, revisão nem arquivo: isso só acontece
 * pelo fluxo de revisão e pacotes. Simulação antes de aplicar, tudo ou nada, e cada contêiner alterado vai
 * para a auditoria com os campos mudados.
 */
class MetadataExchangeService {
	public const MAX_TITLE = 255;
	public const MAX_DESCRIPTION = 2000;
	private const EDITABLE = ['title', 'description', 'suitability', 'classification'];
	private const EXPORT_ONLY = ['team', 'state', 'revision', 'suitability_label', 'created_at', 'updated_at', 'size', 'sha256', 'path'];
	/** Quantos contêineres citar na auditoria de uma importação. */
	private const AUDIT_IDS = 100;

	public function __construct(
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly TeamMapper $teams,
		private readonly ReviewService $reviews,
		private readonly ProjectService $projects,
		private readonly ProjectAccessService $access,
		private readonly SuitabilityService $suitability,
		private readonly ClassificationService $classification,
		private readonly StructureBuilder $builder,
		private readonly StateFormatter $formatter,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
		private readonly ITimeFactory $time,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
	) {
	}

	/**
	 * O registro de documentos que o usuário pode ver.
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @return array{filename: string, mime: string, content: string}
	 * @throws ProjectException INVALID quando o formato é desconhecido
	 */
	public function export(Project $project, string $uid, string $format): array {
		if (!in_array($format, ['csv', 'xlsx'], true)) {
			throw new ProjectException($this->l->t('Unknown file format.'), ProjectException::INVALID);
		}
		$lang = $this->documentLanguage($project);
		$l = $this->l10nFactory->get(Application::APP_ID, $lang);
		$teams = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$teams[$t->getId()] = $t->getCode();
		}
		$visible = array_values(array_filter($this->containers->findByProject($project->getId()), fn (Container $c): bool => $this->reviews->canSeeContainer($project, $uid, $c)));
		$sha = $this->currentRevisions($visible);
		$root = null;
		try {
			$root = $this->builder->projectRoot($project);
		} catch (Throwable) {
			// sem a pasta da obra o registro sai sem os caminhos
		}
		$headers = $this->headers($l);
		$rows = [array_values($headers)];
		foreach ($visible as $c) {
			$state = new RevisionState(ContainerState::from($c->getState()), $c->getSharedRev(), $c->getPublishedRev(), $c->getWipVersion(), $c->getArchivedRev());
			$rev = $sha[$c->getId()] ?? null;
			$rows[] = [
				$c->getContainerId(), (string)$c->getTitle(), (string)$c->getDescription(), $teams[$c->getTeamId()] ?? '',
				$this->formatter->name($state->state, $l), $this->formatter->code($state, $l),
				(string)$c->getSuitabilityCode(), $this->suitabilityLabel($project, $c, $l), (string)$c->getClassificationCode(),
				$this->date($c->getCreatedAt()), $this->date($c->getUpdatedAt()),
				$rev?->getSize() !== null ? (string)$rev->getSize() : '', (string)($rev?->getSha256() ?? ''),
				$root !== null ? $this->pathOf($root, $c) : '',
			];
		}
		$base = preg_replace('/[^A-Za-z0-9_-]+/', '_', $project->getCode() . '-registry') ?? 'registry';
		$this->audit->log($project->getId(), $uid, 'metadata.exported', 'project', (string)$project->getId(), ['format' => $format, 'rows' => count($rows) - 1, 'language' => $lang]);
		return $format === 'csv'
			? ['filename' => $base . '.csv', 'mime' => 'text/csv; charset=utf-8', 'content' => Csv::write($rows)]
			: ['filename' => $base . '.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'content' => Xlsx::write($rows, 'Registry')];
	}

	/**
	 * Importa metadados de uma planilha exportada daqui (ou de outro CDE com as mesmas colunas).
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @param string $content o arquivo (texto do CSV ou bytes do XLSX)
	 * @return array{dryRun: bool, applied: bool, changed: int, unchanged: int, errors: int, rows: list<array{line: int, action: string, containerId: string, changes: list<array{field: string, from: string, to: string}>, messages: list<string>}>}
	 * @throws ProjectException INVALID (arquivo ilegível, sem colunas) ou CONFLICT (obra encerrada)
	 * @throws \OCA\BimCde\Exception\AccessDeniedException quando o usuário não é administrador da obra
	 */
	public function import(Project $project, string $uid, string $format, string $content, bool $dryRun): array {
		$this->access->assertRole($uid, $project->getId(), Role::Admin);
		if ($project->getStatus() === Project::STATUS_CLOSED) {
			throw new ProjectException($this->l->t('The project is closed.'), ProjectException::CONFLICT);
		}
		$table = $this->readTable($format, $content);
		if (count($table) < 2) {
			throw new ProjectException($this->l->t('The file has no data rows.'), ProjectException::INVALID);
		}
		$map = $this->headerMap($project, array_shift($table));
		if (!isset($map['container_id'])) {
			throw new ProjectException($this->l->t('A required column is missing from the file: %s.', [$this->headers($this->l)['container_id']]), ProjectException::INVALID);
		}
		if (array_intersect(self::EDITABLE, array_keys($map)) === []) {
			throw new ProjectException($this->l->t('The file has no metadata column to import (title, description, suitability or classification).'), ProjectException::INVALID);
		}
		$byId = [];
		foreach ($this->containers->findByProject($project->getId()) as $c) {
			$byId[$c->getContainerId()] = $c;
		}
		$hasTable = $this->classification->count($project->getId()) > 0;
		$report = [];
		$plan = [];
		$seen = [];
		foreach ($table as $i => $cells) {
			$line = $i + 2;
			$get = static fn (string $k): ?string => isset($map[$k]) ? trim((string)($cells[$map[$k]] ?? '')) : null;
			$id = (string)$get('container_id');
			$changes = [];
			$messages = [];
			$action = 'error';
			try {
				$c = $byId[$id] ?? null;
				if ($c === null) {
					throw new ProjectException($this->l->t('There is no container "%s" in this project.', [$id]), ProjectException::INVALID);
				}
				if (isset($seen[$id])) {
					throw new ProjectException($this->l->t('Repeated in line %d of the file.', [$seen[$id]]), ProjectException::INVALID);
				}
				$seen[$id] = $line;
				$new = $this->newValues($project, $c, $get, $hasTable);
				foreach ($new as $field => $value) {
					$old = $this->current($c, $field);
					if ($old !== $value) {
						$changes[] = ['field' => $field, 'from' => $old, 'to' => $value];
					}
				}
				$action = $changes === [] ? 'unchanged' : 'update';
				if ($changes !== []) {
					$plan[] = [$c, $new, $changes];
				}
			} catch (ProjectException $e) {
				$messages[] = $e->getMessage();
			}
			$report[] = ['line' => $line, 'action' => $action, 'containerId' => $id, 'changes' => $changes, 'messages' => $messages];
		}
		$by = array_count_values(array_column($report, 'action'));
		$errors = $by['error'] ?? 0;
		$applied = false;
		if (!$dryRun && $errors === 0) {
			$this->apply($project, $uid, $plan);
			$applied = true;
		}
		return ['dryRun' => $dryRun, 'applied' => $applied, 'changed' => $by['update'] ?? 0, 'unchanged' => $by['unchanged'] ?? 0, 'errors' => $errors, 'rows' => $report];
	}

	// ----------------------------------------------------------------------------------------------------

	/**
	 * Valores novos de cada coluna editável presente no arquivo.
	 *
	 * @param callable(string): ?string $get
	 * @return array<string, string>
	 * @throws ProjectException
	 */
	private function newValues(Project $project, Container $c, callable $get, bool $hasTable): array {
		$new = [];
		$title = $get('title');
		if ($title !== null) {
			if (mb_strlen($title) > self::MAX_TITLE) {
				throw new ProjectException($this->l->t('The title can have %d characters at most.', [self::MAX_TITLE]), ProjectException::INVALID);
			}
			$new['title'] = $title;
		}
		$description = $get('description');
		if ($description !== null) {
			if (mb_strlen($description) > self::MAX_DESCRIPTION) {
				throw new ProjectException($this->l->t('The description can have %d characters at most.', [self::MAX_DESCRIPTION]), ProjectException::INVALID);
			}
			$new['description'] = $description;
		}
		$suitability = $get('suitability');
		if ($suitability !== null) {
			if ($suitability !== '' && !$this->suitabilityApplies($project, $c, $suitability)) {
				throw new ProjectException($this->l->t('The suitability code "%s" does not exist or does not apply to this container.', [$suitability]), ProjectException::INVALID);
			}
			$new['suitability'] = $suitability;
		}
		$classification = $get('classification');
		if ($classification !== null) {
			if ($classification !== '' && (mb_strlen($classification) > ClassificationService::MAX_CODE || ($hasTable && !$this->classification->has($project->getId(), $classification)))) {
				throw new ProjectException($this->l->t('The classification code is not in the classification table of the project.'), ProjectException::INVALID);
			}
			$new['classification'] = $classification;
		}
		return $new;
	}

	/** O código de adequação existe na obra e vale para o estado do contêiner? (arquivado: qualquer estado) */
	private function suitabilityApplies(Project $project, Container $c, string $code): bool {
		$state = ContainerState::from($c->getState());
		if ($state === ContainerState::Archived) {
			return $this->suitability->isValid($project->getId(), $code, ContainerState::Shared) || $this->suitability->isValid($project->getId(), $code, ContainerState::Published);
		}
		return $this->suitability->isValid($project->getId(), $code, $state === ContainerState::Published ? ContainerState::Published : ContainerState::Shared);
	}

	private function current(Container $c, string $field): string {
		return match ($field) {
			'title' => (string)$c->getTitle(),
			'description' => (string)$c->getDescription(),
			'suitability' => (string)$c->getSuitabilityCode(),
			default => (string)$c->getClassificationCode(),
		};
	}

	/** @param list<array{0: Container, 1: array<string, string>, 2: list<array{field: string, from: string, to: string}>}> $plan */
	private function apply(Project $project, string $uid, array $plan): void {
		if ($plan === []) {
			return;
		}
		$now = $this->time->getTime();
		$this->db->beginTransaction();
		try {
			foreach ($plan as [$c, $new]) {
				foreach ($new as $field => $value) {
					$v = $value === '' ? null : $value;
					match ($field) {
						'title' => $c->setTitle($v),
						'description' => $c->setDescription($v),
						'suitability' => $c->setSuitabilityCode($v),
						default => $c->setClassificationCode($v),
					};
				}
				$c->setUpdatedAt($now);
				$c->setUpdatedBy($uid);
				$this->containers->update($c);
			}
			$this->db->commit();
		} catch (Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		$this->audit->log($project->getId(), $uid, 'metadata.imported', 'project', (string)$project->getId(), [
			'containers' => count($plan),
			'ids' => array_slice(array_map(static fn (array $p): string => $p[0]->getContainerId(), $plan), 0, self::AUDIT_IDS),
			'fields' => array_values(array_unique(array_merge(...array_map(static fn (array $p): array => array_column($p[2], 'field'), $plan)))),
		]);
	}

	/**
	 * A revisão em vigor de cada contêiner (a última `accepted` se publicado, a última `approved` se compartilhado).
	 *
	 * @param list<Container> $containers
	 * @return array<int, ContainerRevision>
	 */
	private function currentRevisions(array $containers): array {
		$ids = array_map(static fn (Container $c): int => $c->getId(), $containers);
		if ($ids === []) {
			return [];
		}
		$approved = $this->revisions->latestByDecision($ids, 'approved');
		$accepted = $this->revisions->latestByDecision($ids, 'accepted');
		$out = [];
		foreach ($containers as $c) {
			$r = $c->getPublishedRev() > 0 ? ($accepted[$c->getId()] ?? null) : ($approved[$c->getId()] ?? null);
			if ($r !== null) {
				$out[$c->getId()] = $r;
			}
		}
		return $out;
	}

	/** Caminho do arquivo em vigor, relativo à pasta da obra; vazio se não há ou não foi achado. */
	private function pathOf(\OCP\Files\Folder $root, Container $c): string {
		$fileId = $c->getPublishedRev() > 0 ? $c->getFileidPublished() : ($c->getSharedRev() > 0 ? $c->getFileidShared() : $c->getFileidWip());
		if ($fileId === null) {
			return '';
		}
		try {
			$node = $root->getById($fileId)[0] ?? null;
			return $node instanceof File ? ltrim($root->getRelativePath($node->getPath()) ?? '', '/') : '';
		} catch (Throwable) {
			return '';
		}
	}

	private function suitabilityLabel(Project $project, Container $c, IL10N $l): string {
		$code = (string)$c->getSuitabilityCode();
		if ($code === '') {
			return '';
		}
		foreach ($this->suitability->forProject($project->getId(), $l->getLanguageCode()) as $s) {
			if ($s['code'] === $code) {
				return $s['label'];
			}
		}
		return '';
	}

	private function date(int $ts): string {
		return (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
	}

	/** Idioma dos documentos da obra: o configurado ou o do modelo. */
	private function documentLanguage(Project $project): string {
		$s = $project->getSettings();
		return is_array($s) && is_string($s['document_language'] ?? null) ? $s['document_language'] : $this->projects->templateOf($project)->language;
	}

	/** @return list<list<string>> */
	private function readTable(string $format, string $content): array {
		try {
			return match ($format) {
				'csv' => Csv::read($content),
				'xlsx' => Xlsx::read($content),
				default => throw new ProjectException($this->l->t('Unknown file format.'), ProjectException::INVALID),
			};
		} catch (InvalidArgumentException $e) {
			throw new ProjectException(match ($e->getMessage()) {
				'too_large' => $this->l->t('The file is too large (4 MB at most).'),
				'too_many_rows' => $this->l->t('The file has too many rows (5000 at most).'),
				'too_many_columns' => $this->l->t('The file has too many columns.'),
				default => $this->l->t('The file could not be read. Send a CSV or XLSX file exported from the register.'),
			}, ProjectException::INVALID, $e);
		}
	}

	/**
	 * Cabeçalhos no idioma dado (literais para a extração de textos).
	 *
	 * @return array<string, string>
	 */
	private function headers(IL10N $l): array {
		return [
			'container_id' => $l->t('Container ID'),
			'title' => $l->t('Title'),
			'description' => $l->t('Description'),
			'team' => $l->t('Team'),
			'state' => $l->t('State'),
			'revision' => $l->t('Revision'),
			'suitability' => $l->t('Suitability code'),
			'suitability_label' => $l->t('Suitability'),
			'classification' => $l->t('Classification'),
			'created_at' => $l->t('Created on'),
			'updated_at' => $l->t('Updated on'),
			'size' => $l->t('Size (bytes)'),
			'sha256' => $l->t('SHA-256'),
			'path' => $l->t('Path'),
		];
	}

	/**
	 * Coluna de cada campo: aceita a chave, o nome em inglês, no idioma dos documentos da obra e no de quem importa.
	 *
	 * @param list<string> $header
	 * @return array<string, int>
	 */
	private function headerMap(Project $project, array $header): array {
		$names = [];
		$sets = [
			$this->headers($this->l),
			$this->headers($this->l10nFactory->get(Application::APP_ID, $this->documentLanguage($project))),
			$this->headers($this->l10nFactory->get(Application::APP_ID, 'en')),
		];
		foreach (array_reverse($sets) as $set) {
			foreach ($set as $key => $label) {
				$names[mb_strtolower(trim($label))] = $key;
			}
		}
		foreach (array_merge(['container_id'], self::EDITABLE, self::EXPORT_ONLY) as $key) {
			$names[$key] = $key;
		}
		$map = [];
		foreach ($header as $i => $h) {
			$key = $names[mb_strtolower(trim($h))] ?? null;
			if ($key !== null && !isset($map[$key])) {
				$map[$key] = $i;
			}
		}
		return $map;
	}
}
