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
use OCA\BimCde\Db\ContainerRevisionMapper;
use OCA\BimCde\Db\Deliverable;
use OCA\BimCde\Db\DeliverableMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\Team;
use OCA\BimCde\Db\TeamMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\ContainerState;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Spreadsheet\Csv;
use OCA\BimCde\Spreadsheet\Xlsx;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\L10N\IFactory;

/**
 * Plano de entregas da obra (etapa 5.8; ISO 19650-2 §5.4.4–5.4.5): o TIDP de cada equipe e o MIDP consolidado.
 *
 * Um **entregável** é um contêiner previsto: ID (nome do arquivo sem extensão, validado pela convenção de
 * nomenclatura da obra), título, equipe, marco, data prevista, responsável e o estado-alvo (compartilhado ou
 * publicado). Ele vira **entregue** sozinho, sem ninguém marcar: quando existe um contêiner da **mesma equipe**
 * com aquele ID e uma decisão registrada que leva ao estado-alvo (`approved` para compartilhado, `accepted` para
 * publicado). Atrasado = não entregue e data prevista anterior a hoje.
 *
 * **Visibilidade:** administrador, parte fornecedora líder e parte requerente veem o plano inteiro (o MIDP);
 * líder e membro de equipe veem só as suas equipes (o TIDP); leitor não vê. **Edição:** administrador e parte
 * líder em qualquer equipe; líder de equipe só na sua.
 *
 * Troca por planilha: CSV (vírgula ou ponto e vírgula) e XLSX, com cabeçalhos no idioma de quem exporta (a
 * importação aceita os nomes em inglês e no idioma de quem importa). Importação em duas fases (simulação e
 * aplicação) e tudo-ou-nada: qualquer linha com erro impede a aplicação.
 */
class DeliverableService {
	public const STATES = ['shared', 'published'];
	private const KEYS = ['container_id', 'title', 'team', 'milestone', 'due_date', 'responsible', 'target_state'];
	private const EXPORT_ONLY = ['status', 'delivered_at'];

	public function __construct(
		private readonly DeliverableMapper $deliverables,
		private readonly ContainerMapper $containers,
		private readonly ContainerRevisionMapper $revisions,
		private readonly TeamMapper $teams,
		private readonly ProjectAccessService $access,
		private readonly NamingService $naming,
		private readonly AuditService $audit,
		private readonly ITimeFactory $time,
		private readonly IFactory $l10nFactory,
		private readonly IL10N $l,
		private readonly IDBConnection $db,
	) {
	}

	/**
	 * O plano visível ao usuário, com a situação de cada item e os indicadores.
	 *
	 * @return array{items: list<array<string, mixed>>, indicators: array<string, mixed>, teams: list<array{id: int, code: string, name: string, canEdit: bool}>, canEdit: bool, canSeeAll: bool, today: string}
	 */
	public function plan(Project $project, string $uid): array {
		$scope = $this->scope($project, $uid);
		$teams = $this->teams->findByProject($project->getId());
		$items = $this->present($project, $this->deliverables->findByProject($project->getId(), $scope['view']), $teams);
		return [
			'items' => $items,
			'indicators' => $this->indicators($items),
			'teams' => array_values(array_map(fn (Team $t): array => [
				'id' => $t->getId(), 'code' => $t->getCode(), 'name' => $t->getName(),
				'canEdit' => $this->canEdit($scope, $t->getId()),
			], array_filter($teams, static fn (Team $t): bool => $scope['view'] === null || in_array($t->getId(), $scope['view'], true)))),
			'canEdit' => $scope['editAll'] || $scope['edit'] !== [],
			'canSeeAll' => $scope['view'] === null,
			'today' => $this->today(),
		];
	}

	/**
	 * @param array<string, mixed> $data `containerId`, `title`, `teamId`, `milestone`, `dueDate`, `responsible`, `targetState`
	 * @throws ProjectException INVALID / CONFLICT / FORBIDDEN
	 * @throws AccessDeniedException
	 */
	public function create(Project $project, string $uid, array $data): Deliverable {
		$this->assertActive($project);
		$scope = $this->scope($project, $uid);
		$teams = $this->teamsById($project);
		if ($this->deliverables->countByProject($project->getId()) >= DeliverableMapper::MAX_PER_PROJECT) {
			throw new ProjectException($this->l->t('The delivery plan is full (%d items at most).', [DeliverableMapper::MAX_PER_PROJECT]), ProjectException::INVALID);
		}
		$fields = $this->normalise($project, $this->str($data['containerId'] ?? ''), $this->str($data['title'] ?? ''), $this->teamFromId($teams, $data['teamId'] ?? null), $this->str($data['milestone'] ?? ''), $this->str($data['dueDate'] ?? ''), $this->str($data['responsible'] ?? ''), $this->str($data['targetState'] ?? 'shared'));
		$this->assertCanEdit($scope, $fields['team']);
		$d = new Deliverable();
		$d->setProjectId($project->getId());
		$this->fill($d, $fields);
		$now = $this->time->getTime();
		$d->setCreatedBy($uid);
		$d->setCreatedAt($now);
		$d->setUpdatedBy($uid);
		$d->setUpdatedAt($now);
		try {
			$d = $this->deliverables->insert($d);
		} catch (DbException $e) {
			throw $this->duplicate($e, $fields['containerId']);
		}
		$this->audit->log($project->getId(), $uid, 'deliverable.created', 'deliverable', (string)$d->getId(), ['container' => $fields['containerId'], 'target' => $fields['targetState']]);
		return $d;
	}

	/**
	 * @param array<string, mixed> $data os mesmos campos de `create`
	 * @throws ProjectException
	 * @throws AccessDeniedException
	 */
	public function update(Project $project, string $uid, int $id, array $data): Deliverable {
		$this->assertActive($project);
		$scope = $this->scope($project, $uid);
		$d = $this->find($project, $id);
		$this->assertCanEdit($scope, $d->getTeamId());
		$teams = $this->teamsById($project);
		$fields = $this->normalise($project, $this->str($data['containerId'] ?? $d->getContainerCode()), $this->str($data['title'] ?? $d->getTitle()), $this->teamFromId($teams, $data['teamId'] ?? $d->getTeamId()), $this->str($data['milestone'] ?? ($d->getMilestone() ?? '')), $this->str($data['dueDate'] ?? ($d->getDueDate() ?? '')), $this->str($data['responsible'] ?? ($d->getResponsible() ?? '')), $this->str($data['targetState'] ?? $d->getTargetState()));
		$this->assertCanEdit($scope, $fields['team']);
		$this->fill($d, $fields);
		$d->setUpdatedBy($uid);
		$d->setUpdatedAt($this->time->getTime());
		try {
			$d = $this->deliverables->update($d);
		} catch (DbException $e) {
			throw $this->duplicate($e, $fields['containerId']);
		}
		$this->audit->log($project->getId(), $uid, 'deliverable.updated', 'deliverable', (string)$d->getId(), ['container' => $fields['containerId'], 'target' => $fields['targetState']]);
		return $d;
	}

	/** @throws ProjectException @throws AccessDeniedException */
	public function delete(Project $project, string $uid, int $id): void {
		$this->assertActive($project);
		$scope = $this->scope($project, $uid);
		$d = $this->find($project, $id);
		$this->assertCanEdit($scope, $d->getTeamId());
		$this->deliverables->delete($d);
		$this->audit->log($project->getId(), $uid, 'deliverable.deleted', 'deliverable', (string)$id, ['container' => $d->getContainerCode(), 'target' => $d->getTargetState()]);
	}

	/**
	 * Exporta o plano que o usuário pode ver.
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @param string|null $teamCode só uma equipe (TIDP); nulo = tudo o que o usuário vê (MIDP)
	 * @return array{filename: string, mime: string, content: string}
	 * @throws ProjectException INVALID quando o formato ou a equipe não existe
	 */
	public function export(Project $project, string $uid, string $format, ?string $teamCode = null): array {
		if (!in_array($format, ['csv', 'xlsx'], true)) {
			throw new ProjectException($this->l->t('Unknown file format.'), ProjectException::INVALID);
		}
		$scope = $this->scope($project, $uid);
		$teams = $this->teams->findByProject($project->getId());
		$view = $scope['view'];
		$scopeName = 'MIDP';
		if ($teamCode !== null && $teamCode !== '') {
			$team = null;
			foreach ($teams as $t) {
				if ($t->getCode() === $teamCode) {
					$team = $t;
				}
			}
			if ($team === null || ($view !== null && !in_array($team->getId(), $view, true))) {
				throw new ProjectException($this->l->t('Team not found.'), ProjectException::NOT_FOUND);
			}
			$view = [$team->getId()];
			$scopeName = 'TIDP-' . $team->getCode();
		}
		$lang = $this->l->getLanguageCode();
		$l = $this->l10nFactory->get(Application::APP_ID, $lang);
		$headers = $this->headers($l);
		$rows = [array_values($headers)];
		foreach ($this->present($project, $this->deliverables->findByProject($project->getId(), $view), $teams) as $it) {
			$rows[] = [
				(string)$it['containerId'], (string)$it['title'], (string)$it['teamCode'], (string)($it['milestone'] ?? ''),
				(string)($it['dueDate'] ?? ''), (string)($it['responsible'] ?? ''), $this->stateName((string)$it['targetState'], $l),
				$this->statusName((string)$it['status'], $l), (string)($it['deliveredAt'] ?? ''),
			];
		}
		$base = preg_replace('/[^A-Za-z0-9_-]+/', '_', $project->getCode() . '-' . $scopeName) ?? 'plan';
		$this->audit->log($project->getId(), $uid, 'deliverable.exported', 'project', (string)$project->getId(), ['format' => $format, 'rows' => count($rows) - 1]);
		return $format === 'csv'
			? ['filename' => $base . '.csv', 'mime' => 'text/csv; charset=utf-8', 'content' => Csv::write($rows)]
			: ['filename' => $base . '.xlsx', 'mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'content' => Xlsx::write($rows, $scopeName)];
	}

	/**
	 * Importa uma planilha, criando ou atualizando entregáveis pela chave (ID do contêiner + estado-alvo).
	 *
	 * Com `$dryRun` só diz o que aconteceria. Qualquer linha com erro impede a aplicação (`applied` falso).
	 *
	 * @param string $format `csv` ou `xlsx`
	 * @param string $content o arquivo (texto do CSV ou bytes do XLSX)
	 * @return array{dryRun: bool, applied: bool, created: int, updated: int, unchanged: int, errors: int, rows: list<array{line: int, action: string, containerId: string, targetState: string, messages: list<string>}>}
	 * @throws ProjectException INVALID quando o arquivo não pode ser lido
	 */
	public function import(Project $project, string $uid, string $format, string $content, bool $dryRun): array {
		if (!$dryRun) {
			$this->assertActive($project);
		}
		$scope = $this->scope($project, $uid);
		if (!$scope['editAll'] && $scope['edit'] === []) {
			throw new AccessDeniedException();
		}
		$table = $this->readTable($format, $content);
		if (count($table) < 2) {
			throw new ProjectException($this->l->t('The file has no data rows.'), ProjectException::INVALID);
		}
		$map = $this->headerMap(array_shift($table));
		foreach (['container_id', 'title', 'team'] as $required) {
			if (!isset($map[$required])) {
				throw new ProjectException($this->l->t('A required column is missing from the file: %s.', [$this->headers($this->l)[$required]]), ProjectException::INVALID);
			}
		}
		$teamsByCode = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$teamsByCode[$t->getCode()] = $t;
		}
		$existing = [];
		foreach ($this->deliverables->findByProject($project->getId(), null) as $d) {
			$existing[$d->getContainerCode() . "\0" . $d->getTargetState()] = $d;
		}
		$report = [];
		$plan = [];
		$seen = [];
		$total = count($existing);
		foreach ($table as $i => $cells) {
			$line = $i + 2;
			$get = static fn (string $k): string => isset($map[$k]) ? trim((string)($cells[$map[$k]] ?? '')) : '';
			$messages = [];
			$containerId = $get('container_id');
			$state = $this->parseState($get('target_state'));
			$action = 'error';
			try {
				$team = $teamsByCode[$get('team')] ?? null;
				if ($team === null) {
					throw new ProjectException($this->l->t('Team "%s" does not exist in this project.', [$get('team')]), ProjectException::INVALID);
				}
				$fields = $this->normalise($project, $containerId, $get('title'), $team, $get('milestone'), $get('due_date'), $get('responsible'), $state);
				$this->assertCanEdit($scope, $team->getId());
				$key = $fields['containerId'] . "\0" . $fields['targetState'];
				if (isset($seen[$key])) {
					throw new ProjectException($this->l->t('Repeated in line %d of the file.', [$seen[$key]]), ProjectException::INVALID);
				}
				$seen[$key] = $line;
				$current = $existing[$key] ?? null;
				if ($current === null) {
					$action = 'create';
					$total++;
				} elseif ($this->same($current, $fields)) {
					$action = 'unchanged';
				} else {
					$action = 'update';
					if (!$this->canEdit($scope, $current->getTeamId())) {
						throw new ProjectException($this->l->t('You cannot change items of another team.'), ProjectException::FORBIDDEN);
					}
				}
				$plan[] = [$action, $fields, $current];
			} catch (ProjectException|AccessDeniedException $e) {
				$messages[] = $e instanceof AccessDeniedException ? $this->l->t('You cannot change items of another team.') : $e->getMessage();
				$action = 'error';
			}
			$report[] = ['line' => $line, 'action' => $action, 'containerId' => $containerId, 'targetState' => $state, 'messages' => $messages];
		}
		if ($total > DeliverableMapper::MAX_PER_PROJECT) {
			throw new ProjectException($this->l->t('The delivery plan is full (%d items at most).', [DeliverableMapper::MAX_PER_PROJECT]), ProjectException::INVALID);
		}
		$by = array_count_values(array_column($report, 'action'));
		$created = $by['create'] ?? 0;
		$updated = $by['update'] ?? 0;
		$unchanged = $by['unchanged'] ?? 0;
		$errors = $by['error'] ?? 0;
		$applied = false;
		if (!$dryRun && $errors === 0) {
			$this->apply($project, $uid, $plan);
			$applied = true;
			$this->audit->log($project->getId(), $uid, 'deliverable.imported', 'project', (string)$project->getId(), ['created' => $created, 'updated' => $updated]);
		}
		return ['dryRun' => $dryRun, 'applied' => $applied, 'created' => $created, 'updated' => $updated, 'unchanged' => $unchanged, 'errors' => $errors, 'rows' => $report];
	}

	/**
	 * O entregável já foi entregue (existe contêiner da equipe com a decisão que leva ao estado-alvo)? Reservado
	 * às notificações de prazo (D-3), que ainda não usam o plano de entregas.
	 */
	public function isDelivered(Project $project, Deliverable $d): bool {
		return ($this->deliveries($project->getId(), [$d])[$d->getId()] ?? null) !== null;
	}

	// ----------------------------------------------------------------------------------------------------

	/** @param list<array{0: string, 1: array<string, mixed>, 2: ?Deliverable}> $plan */
	private function apply(Project $project, string $uid, array $plan): void {
		$now = $this->time->getTime();
		// tudo ou nada: uma falha no meio (por exemplo, uma corrida por ID duplicado) não deixa importação parcial
		$this->db->beginTransaction();
		try {
			foreach ($plan as [$action, $fields, $current]) {
				if ($action === 'unchanged') {
					continue;
				}
				$d = $current ?? new Deliverable();
				if ($current === null) {
					$d->setProjectId($project->getId());
					$d->setCreatedBy($uid);
					$d->setCreatedAt($now);
				}
				$this->fill($d, $fields);
				$d->setUpdatedBy($uid);
				$d->setUpdatedAt($now);
				try {
					$current === null ? $this->deliverables->insert($d) : $this->deliverables->update($d);
				} catch (DbException $e) {
					throw $this->duplicate($e, (string)$fields['containerId']);
				}
			}
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/**
	 * @return array{containerId: string, title: string, team: Team, milestone: ?string, dueDate: ?string, responsible: ?string, targetState: string}
	 * @throws ProjectException
	 */
	private function normalise(Project $project, string $containerId, string $title, Team $team, string $milestone, string $dueDate, string $responsible, string $targetState): array {
		$containerId = trim($containerId);
		$title = trim($title);
		$milestone = trim($milestone);
		$responsible = trim($responsible);
		if ($containerId === '' || mb_strlen($containerId) > 255) {
			throw new ProjectException($this->l->t('The container ID is required (255 characters at most).'), ProjectException::INVALID);
		}
		// o nome entra na validação como se fosse um arquivo, para a convenção ler o ID inteiro
		$check = $this->naming->validate($project, $containerId . '.x', $this->l->getLanguageCode());
		if (!$check['valid']) {
			throw new ProjectException($this->l->t('The container ID does not follow the naming convention: %s', [implode(' ', array_map(static fn (array $e): string => $e['message'], $check['errors']))]), ProjectException::INVALID);
		}
		if ($title === '' || mb_strlen($title) > 255) {
			throw new ProjectException($this->l->t('The title is required (255 characters at most).'), ProjectException::INVALID);
		}
		if (mb_strlen($milestone) > 120) {
			throw new ProjectException($this->l->t('The milestone can have 120 characters at most.'), ProjectException::INVALID);
		}
		if (mb_strlen($responsible) > 64) {
			throw new ProjectException($this->l->t('The person responsible can have 64 characters at most.'), ProjectException::INVALID);
		}
		if (!in_array($targetState, self::STATES, true)) {
			throw new ProjectException($this->l->t('The target state must be shared or published.'), ProjectException::INVALID);
		}
		return [
			'containerId' => $containerId, 'title' => $title, 'team' => $team,
			'milestone' => $milestone === '' ? null : $milestone,
			'dueDate' => $this->parseDate($dueDate),
			'responsible' => $responsible === '' ? null : $responsible,
			'targetState' => $targetState,
		];
	}

	/** @param array<string, mixed> $f */
	private function fill(Deliverable $d, array $f): void {
		/** @var Team $team */
		$team = $f['team'];
		$d->setTeamId($team->getId());
		$d->setContainerCode((string)$f['containerId']);
		$d->setTitle((string)$f['title']);
		$d->setMilestone($f['milestone']);
		$d->setDueDate($f['dueDate']);
		$d->setResponsible($f['responsible']);
		$d->setTargetState((string)$f['targetState']);
	}

	/** @param array<string, mixed> $f */
	private function same(Deliverable $d, array $f): bool {
		/** @var Team $team */
		$team = $f['team'];
		return $d->getTeamId() === $team->getId() && $d->getTitle() === $f['title'] && $d->getMilestone() === $f['milestone']
			&& $d->getDueDate() === $f['dueDate'] && $d->getResponsible() === $f['responsible'];
	}

	/** `AAAA-MM-DD`, também aceita `DD/MM/AAAA` (planilhas pt_BR); vazio = sem data. */
	private function parseDate(string $value): ?string {
		$value = trim($value);
		if ($value === '') {
			return null;
		}
		if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) === 1) {
			$value = sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
		}
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 2000 || (int)$m[1] > 2200) {
			throw new ProjectException($this->l->t('The date "%s" is not valid; use YYYY-MM-DD.', [$value]), ProjectException::INVALID);
		}
		return $value;
	}

	/** Estado-alvo a partir do que vem na planilha (neutro, nome ou letra em pt_BR/en). */
	private function parseState(string $value): string {
		$v = mb_strtolower(trim($value));
		return match (true) {
			$v === '' , in_array($v, ['shared', 'compartilhado', 'c', 's'], true) => 'shared',
			in_array($v, ['published', 'publicado', 'p'], true) => 'published',
			default => $v,
		};
	}

	/**
	 * Situação de cada entregável.
	 *
	 * @param list<Deliverable> $items
	 * @param list<Team> $teams
	 * @return list<array<string, mixed>>
	 */
	private function present(Project $project, array $items, array $teams): array {
		$byId = [];
		foreach ($teams as $t) {
			$byId[$t->getId()] = $t;
		}
		$deliveries = $this->deliveries($project->getId(), $items);
		$today = $this->today();
		$out = [];
		foreach ($items as $d) {
			$at = $deliveries[$d->getId()] ?? null;
			$due = $d->getDueDate();
			$status = $at !== null ? 'delivered' : ($due !== null && $due < $today ? 'overdue' : 'pending');
			$out[] = $d->jsonSerialize() + [
				'containerId' => $d->getContainerCode(),
				'teamCode' => isset($byId[$d->getTeamId()]) ? $byId[$d->getTeamId()]->getCode() : '',
				'status' => $status,
				'deliveredAt' => $at,
				'late' => $at !== null && $due !== null && $at > $due,
			];
		}
		return $out;
	}

	/**
	 * Data (UTC, `AAAA-MM-DD`) em que cada entregável foi entregue pela primeira vez; ausente = não entregue.
	 *
	 * @param list<Deliverable> $items
	 * @return array<int, string> por id do entregável
	 */
	private function deliveries(int $projectId, array $items): array {
		if ($items === []) {
			return [];
		}
		/** @var array<string, Container> $byCode */
		$byCode = [];
		foreach ($this->containers->findByProject($projectId) as $c) {
			$byCode[$c->getContainerId()] = $c;
		}
		$ids = array_map(static fn (Container $c): int => $c->getId(), $byCode);
		$approved = $ids === [] ? [] : $this->revisions->firstByDecision(array_values($ids), 'approved');
		$accepted = $ids === [] ? [] : $this->revisions->firstByDecision(array_values($ids), 'accepted');
		$out = [];
		foreach ($items as $d) {
			$c = $byCode[$d->getContainerCode()] ?? null;
			if ($c === null || $c->getTeamId() !== $d->getTeamId()) {
				continue;
			}
			$r = $d->getTargetState() === ContainerState::Published->value ? ($accepted[$c->getId()] ?? null) : ($approved[$c->getId()] ?? null);
			if ($r !== null) {
				$out[$d->getId()] = (new DateTimeImmutable('@' . $r->getDecidedAt()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
			}
		}
		return $out;
	}

	/**
	 * Previsto × realizado por marco e por equipe.
	 *
	 * @param list<array<string, mixed>> $items
	 * @return array{total: array<string, int>, byMilestone: list<array<string, mixed>>, byTeam: list<array<string, mixed>>}
	 */
	private function indicators(array $items): array {
		$blank = static fn (): array => ['total' => 0, 'delivered' => 0, 'late' => 0, 'overdue' => 0, 'pending' => 0];
		$bump = static function (array &$bucket, array $it): void {
			$bucket['total']++;
			$bucket[(string)$it['status']]++;
			if ($it['late'] === true) {
				$bucket['late']++;
			}
		};
		$total = $blank();
		$ms = [];
		$tm = [];
		foreach ($items as $it) {
			$bump($total, $it);
			$m = (string)($it['milestone'] ?? '');
			$ms[$m] ??= ['milestone' => $m === '' ? null : $m] + $blank();
			$bump($ms[$m], $it);
			$t = (string)$it['teamCode'];
			$tm[$t] ??= ['team' => $t] + $blank();
			$bump($tm[$t], $it);
		}
		ksort($ms);
		ksort($tm);
		return ['total' => $total, 'byMilestone' => array_values($ms), 'byTeam' => array_values($tm)];
	}

	/**
	 * @return array{view: ?list<int>, editAll: bool, edit: list<int>}
	 * @throws AccessDeniedException
	 */
	private function scope(Project $project, string $uid): array {
		$roles = $this->access->getRoles($uid, $project->getId());
		$has = static fn (Role $r): bool => in_array($r, $roles, true);
		if (!$has(Role::Admin) && !$has(Role::Lead) && !$has(Role::Appointing) && !$has(Role::TeamLead) && !$has(Role::TeamMember)) {
			throw new AccessDeniedException();
		}
		$all = $has(Role::Admin) || $has(Role::Lead) || $has(Role::Appointing);
		return [
			'view' => $all ? null : $this->access->teamsOf($uid, $project->getId()),
			'editAll' => $has(Role::Admin) || $has(Role::Lead),
			'edit' => $this->access->teamsOf($uid, $project->getId(), Role::TeamLead),
		];
	}

	/** @param array{view: ?list<int>, editAll: bool, edit: list<int>} $scope */
	private function canEdit(array $scope, int $teamId): bool {
		return $scope['editAll'] || in_array($teamId, $scope['edit'], true);
	}

	/**
	 * @param array{view: ?list<int>, editAll: bool, edit: list<int>} $scope
	 * @throws ProjectException FORBIDDEN
	 */
	/** Obra encerrada é somente leitura: o plano de entregas não muda mais (a simulação e a exportação continuam). */
	private function assertActive(Project $project): void {
		if ($project->getStatus() !== Project::STATUS_ACTIVE) {
			throw new ProjectException($this->l->t('The project is closed.'), ProjectException::CONFLICT);
		}
	}

	private function assertCanEdit(array $scope, Team|int $team): void {
		$id = $team instanceof Team ? $team->getId() : $team;
		if (!$this->canEdit($scope, $id)) {
			throw new ProjectException($this->l->t('Only the administrator, the lead appointed party and the team lead can change the delivery plan of a team.'), ProjectException::FORBIDDEN);
		}
	}

	/** @throws ProjectException NOT_FOUND */
	private function find(Project $project, int $id): Deliverable {
		try {
			return $this->deliverables->find($project->getId(), $id);
		} catch (DoesNotExistException) {
			throw new ProjectException($this->l->t('Deliverable not found.'), ProjectException::NOT_FOUND);
		}
	}

	/** @return array<int, Team> */
	private function teamsById(Project $project): array {
		$out = [];
		foreach ($this->teams->findByProject($project->getId()) as $t) {
			$out[$t->getId()] = $t;
		}
		return $out;
	}

	/**
	 * @param array<int, Team> $teams
	 * @throws ProjectException
	 */
	private function teamFromId(array $teams, mixed $id): Team {
		if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
			throw new ProjectException($this->l->t('The team is required.'), ProjectException::INVALID);
		}
		return $teams[(int)$id] ?? throw new ProjectException($this->l->t('Team not found.'), ProjectException::NOT_FOUND);
	}

	private function duplicate(DbException $e, string $code): ProjectException|DbException {
		if ($e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
			return new ProjectException($this->l->t('There is already a deliverable for "%s" with this target state.', [$code]), ProjectException::CONFLICT, $e);
		}
		return $e;
	}

	private function str(mixed $v): string {
		return is_string($v) ? $v : (is_int($v) ? (string)$v : '');
	}

	private function today(): string {
		return (new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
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
				default => $this->l->t('The file could not be read. Send a CSV or XLSX file exported from the plan.'),
			}, ProjectException::INVALID, $e);
		}
	}

	/**
	 * Cabeçalhos das colunas no idioma dado (literais para a extração de textos).
	 *
	 * @return array<string, string>
	 */
	private function headers(IL10N $l): array {
		return [
			'container_id' => $l->t('Container ID'),
			'title' => $l->t('Title'),
			'team' => $l->t('Team'),
			'milestone' => $l->t('Milestone'),
			'due_date' => $l->t('Due date'),
			'responsible' => $l->t('Responsible'),
			'target_state' => $l->t('Target state'),
			'status' => $l->t('Status'),
			'delivered_at' => $l->t('Delivered on'),
		];
	}

	/**
	 * Coluna de cada campo, aceitando a chave, o nome em inglês e o nome no idioma de quem importa.
	 *
	 * @param list<string> $header
	 * @return array<string, int>
	 */
	private function headerMap(array $header): array {
		$names = [];
		$en = $this->l10nFactory->get(Application::APP_ID, 'en');
		foreach ([$this->headers($this->l), $this->headers($en)] as $set) {
			foreach ($set as $key => $label) {
				$names[mb_strtolower(trim($label))] = $key;
			}
		}
		foreach (array_merge(self::KEYS, self::EXPORT_ONLY) as $key) {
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

	private function stateName(string $state, IL10N $l): string {
		return $state === 'published' ? $l->t('Published') : $l->t('Shared');
	}

	private function statusName(string $status, IL10N $l): string {
		return match ($status) {
			'delivered' => $l->t('Delivered'),
			'overdue' => $l->t('Overdue'),
			default => $l->t('Pending'),
		};
	}
}
