<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Bcf\Import\BcfImportException;
use OCA\BimCde\Bcf\Import\BcfPackage;
use OCA\BimCde\Bcf\Import\BcfReader;
use OCA\BimCde\Db\Comment;
use OCA\BimCde\Db\CommentMapper;
use OCA\BimCde\Db\DocRef;
use OCA\BimCde\Db\DocRefMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\RelatedTopic;
use OCA\BimCde\Db\RelatedTopicMapper;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\TopicFile;
use OCA\BimCde\Db\TopicFileMapper;
use OCA\BimCde\Db\TopicMapper;
use OCA\BimCde\Db\Viewpoint;
use OCA\BimCde\Db\ViewpointMapper;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\BcfDefaults;
use OCA\BimCde\Model\Role;
use OCA\BimCde\Service\AuditService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\IL10N;
use OCP\IUserManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Importa um `.bcfzip` para uma obra (etapa 3.7).
 *
 * O arquivo é **dado não confiável**: `BcfPackage` limita o zip e `BcfReader` só interpreta o XML;
 * aqui tudo passa de novo pelos mesmos validadores da API (`ViewpointValidator`, `SnapshotStore`) e
 * só se grava o que a API também aceitaria. Regras:
 *
 * - **Política por GUID** (escolhida pelo usuário): `skip` ignora quem já existe na obra,
 *   `overwrite` atualiza os campos do apontamento existente e acrescenta os comentários e pontos de
 *   vista que faltam (nunca apaga nada), `duplicate` cria sempre um apontamento novo com GUID novo.
 *   Um GUID que já existe em **outra obra** nunca é tocado: o apontamento entra com GUID novo.
 * - **Autoria (R-13):** o e-mail do arquivo só vira usuário do Nextcloud se for de um participante
 *   ativo da obra **e** o importador for `admin`/`lead` (ou for o próprio e-mail dele). Sem isso o
 *   autor fica como texto (`bcf:<texto>`) e ninguém passa por outra pessoa. Todo apontamento
 *   importado recebe um evento `imported` com o importador.
 * - Cada apontamento é gravado numa transação; um que falha não derruba os outros.
 * - Valores fora das listas da obra (tipo, status, prioridade, rótulos) são ajustados e o ajuste vai
 *   para o relatório; as listas da obra nunca são alteradas pela importação.
 */
class BcfImportService {
	public const POLICIES = ['skip', 'overwrite', 'duplicate'];
	/** Teto de linhas por apontamento no relatório devolvido (os totais são sempre completos). */
	private const MAX_REPORT_ROWS = 300;
	private const MAX_WARNINGS = 200;
	private const MAX_VIEWPOINTS = 30;
	private const MAX_COMMENTS = 500;
	/** Tetos por importação inteira (além dos por apontamento): o custo de gravar é por linha. */
	private const MAX_TOTAL_COMMENTS = 50000;
	private const MAX_TOTAL_VIEWPOINTS = 10000;
	/** Depois disso os apontamentos que faltam não são processados (rodar de novo com a política `skip` continua de onde parou). */
	private const MAX_SECONDS = 600;
	private const AUTHOR_COLUMN = 64;
	private const STATUS_ALIASES = ['active' => 'in_progress', 'assigned' => 'in_progress', 'new' => 'open', 'done' => 'resolved', 'solved' => 'resolved'];

	/** @var list<string> */
	private array $warnings = [];
	/** @var array<string, string> */
	private array $authorCache = [];
	private int $totalComments = 0;
	private int $totalViewpoints = 0;

	public function __construct(
		private readonly TopicMapper $topics,
		private readonly TopicFileMapper $files,
		private readonly DocRefMapper $docRefs,
		private readonly RelatedTopicMapper $related,
		private readonly CommentMapper $comments,
		private readonly ViewpointMapper $viewpoints,
		private readonly TopicService $topicService,
		private readonly SnapshotStore $snapshots,
		private readonly BcfAccess $access,
		private readonly AuditService $audit,
		private readonly IDBConnection $db,
		private readonly IUserManager $users,
		private readonly IL10N $l,
		private readonly LoggerInterface $logger,
	) {
	}

	/**
	 * @param string $path caminho do `.bcfzip` (temporário, apagado pelo chamador)
	 * @param string $policy `skip`, `overwrite` ou `duplicate`
	 * @return array{version: string, policy: string, counts: array<string, int>, topics: list<array<string, mixed>>, warnings: list<string>}
	 * @throws AccessDeniedException
	 * @throws ProjectException arquivo inválido, inseguro ou grande demais
	 */
	public function import(Project $project, string $uid, string $path, string $policy): array {
		$access = $this->access->policy($project, $uid);
		if (!$access->canCreate()) {
			throw new AccessDeniedException('Cannot import issues');
		}
		if (!in_array($policy, self::POLICIES, true)) {
			throw new ProjectException($this->l->t('Invalid import policy.'), ProjectException::INVALID);
		}
		$this->warnings = [];
		$this->authorCache = [];
		$this->totalComments = 0;
		$this->totalViewpoints = 0;
		$deadline = time() + self::MAX_SECONDS;
		try {
			$pkg = BcfPackage::open($path);
			$parsed = BcfReader::read($pkg);
		} catch (BcfImportException $e) {
			$this->logger->info('bimcde: importação BCF recusada', ['app' => 'bimcde', 'kind' => $e->kind(), 'reason' => $e->getMessage()]);
			throw new ProjectException(match ($e->kind()) {
				BcfImportException::NOT_A_ZIP => $this->l->t('This is not a valid .bcfzip file.'),
				BcfImportException::UNSAFE => $this->l->t('The file was rejected because it is not safe to import.'),
				BcfImportException::TOO_LARGE => $this->l->t('The file is too large to import.'),
				BcfImportException::UNSUPPORTED => $this->l->t('Unsupported BCF version. Use 2.0, 2.1 or 3.0.'),
				default => $this->l->t('This file does not contain BCF issues.'),
			}, $e->kind() === BcfImportException::TOO_LARGE ? ProjectException::TOO_LARGE : ProjectException::INVALID, $e);
		}
		foreach ($parsed['warnings'] as $w) {
			$this->warn($w);
		}

		$roles = $this->access->roles($project, $uid);
		$manages = in_array(Role::Admin, $roles, true) || in_array(Role::Lead, $roles, true);
		$counts = ['topics' => count($parsed['topics']), 'created' => 0, 'duplicated' => 0, 'updated' => 0, 'skipped' => 0, 'denied' => 0, 'failed' => 0, 'comments' => 0, 'viewpoints' => 0];
		$rows = [];
		$finalGuid = [];
		foreach ($parsed['topics'] as $t) {
			$row = ['guid' => $t['guid'], 'title' => $t['title'], 'result' => 'failed'];
			if (time() > $deadline) {
				$counts['failed']++;
				$row['notes'] = [$this->l->t('Not processed: the time limit of the import was reached. Import the file again with the policy "skip" to continue.')];
				if (count($rows) < self::MAX_REPORT_ROWS) {
					$rows[] = $row;
				}
				continue;
			}
			try {
				$res = $this->importTopic($project, $uid, $access, $manages, $t, $pkg, $policy, $parsed['version']);
				$row['result'] = $res['result'];
				if ($res['notes'] !== []) {
					$row['notes'] = $res['notes'];
				}
				$counts[$res['result']]++;
				$counts['comments'] += $res['comments'];
				$counts['viewpoints'] += $res['viewpoints'];
				// só quem o importador criou ou pôde alterar entra nas ligações (como na API: editar a origem)
				if ($res['guid'] !== null && in_array($res['result'], ['created', 'duplicated', 'updated'], true)) {
					$finalGuid[$t['guid']] = $res['guid'];
				}
			} catch (Throwable $e) {
				$counts['failed']++;
				$this->logger->warning('bimcde: falha ao importar um apontamento BCF', ['app' => 'bimcde', 'exception' => $e]);
				$row['notes'] = [$this->l->t('This issue could not be saved.')];
			}
			if (count($rows) < self::MAX_REPORT_ROWS) {
				$rows[] = $row;
			}
		}
		$this->link($project, $parsed['topics'], $finalGuid);
		$this->audit->log($project->getId(), $uid, 'bcf.imported', 'project', (string)$project->getId(), ['version' => $parsed['version'], 'policy' => $policy] + $counts);
		return ['version' => $parsed['version'], 'policy' => $policy, 'counts' => $counts, 'topics' => $rows, 'warnings' => $this->warnings];
	}

	/**
	 * @param array<string, mixed> $t
	 * @return array{result: string, guid: ?string, notes: list<string>, comments: int, viewpoints: int}
	 */
	private function importTopic(Project $project, string $uid, BcfPolicy $access, bool $manages, array $t, BcfPackage $pkg, string $policy, string $version): array {
		$guid = (string)$t['guid'];
		$existing = null;
		$foreign = false;
		if ($this->topics->exists($guid)) {
			$found = $this->topics->findByGuid($guid);
			if ($found->getProjectId() === $project->getId()) {
				$existing = $found;
			} else {
				$foreign = true;
			}
		}
		if ($existing !== null && $policy === 'skip') {
			return ['result' => 'skipped', 'guid' => $guid, 'notes' => [], 'comments' => 0, 'viewpoints' => 0];
		}
		if ($existing !== null && $policy === 'overwrite' && !$access->canEditTopic($existing->getCreationAuthor())) {
			return ['result' => 'denied', 'guid' => $guid, 'notes' => [$this->l->t('You are not allowed to change this issue.')], 'comments' => 0, 'viewpoints' => 0];
		}
		$overwrite = $existing !== null && $policy === 'overwrite';
		$topicGuid = ($existing !== null && !$overwrite) || $foreign ? BcfDefaults::guid() : $guid;

		$notes = [];
		$fields = $this->fields($project, $uid, $manages, $t, !$overwrite, $notes);
		$room = max(0, self::MAX_TOTAL_VIEWPOINTS - $this->totalViewpoints);
		if (count($t['viewpoints']) > $room) {
			$t['viewpoints'] = array_slice($t['viewpoints'], 0, $room);
			$this->warn($this->l->t('The import limit of viewpoints was reached; the rest was ignored.'));
		}
		$room = max(0, self::MAX_TOTAL_COMMENTS - $this->totalComments);
		if (count($t['comments']) > $room) {
			$t['comments'] = array_slice($t['comments'], 0, $room);
			$this->warn($this->l->t('The import limit of comments was reached; the rest was ignored.'));
		}
		$existingComments = $overwrite ? $this->comments->findByTopic($topicGuid) : [];
		$vps = $this->prepareViewpoints($uid, $t, $pkg, $topicGuid, $overwrite ? count($this->viewpoints->findByTopic($topicGuid)) : 0);
		$cms = $this->prepareComments($uid, $manages, $project, $t, $topicGuid, $vps['map'], count($existingComments), $existingComments);
		$eventValue = ['source' => 'bcfzip', 'bcf_version' => $version, 'original_guid' => $guid, 'original_author' => is_string($t['creation_author']) ? mb_substr($t['creation_author'], 0, 255) : null];
		if ($notes !== []) {
			$eventValue['adjusted'] = array_slice($notes, 0, 10);
		}

		for ($attempt = 0;; $attempt++) {
			$saved = [];
			$this->db->beginTransaction();
			try {
				if ($overwrite && $existing !== null) {
					$topic = $existing;
					$before = BcfSerializer::topic($topic);
					$this->applyFields($topic, $fields);
					$changed = [];
					foreach (BcfSerializer::topic($topic) as $k => $v) {
						if ($before[$k] !== $v) {
							$changed[$k] = ['from' => $before[$k], 'to' => $v];
						}
					}
					if ($changed !== []) {
						$topic->setModifiedDate($this->access->now());
						$topic->setModifiedAuthor($uid);
						$this->topics->update($topic);
						// os mesmos eventos de `TopicService::update`
						if (isset($changed['topic_status'])) {
							$this->topicService->event($project, $topicGuid, $uid, BcfDefaults::EVENT_STATUS, null, $changed['topic_status']);
						}
						if (isset($changed['assigned_to'])) {
							$this->topicService->event($project, $topicGuid, $uid, BcfDefaults::EVENT_ASSIGNED, null, $changed['assigned_to']);
						}
						$others = array_diff(array_keys($changed), ['topic_status', 'assigned_to', 'modified_date', 'modified_author']);
						if ($others !== []) {
							$this->topicService->event($project, $topicGuid, $uid, BcfDefaults::EVENT_UPDATED, null, ['fields' => array_values($others), 'source' => 'bcfzip']);
						}
					}
				} else {
					$topic = new Topic();
					$topic->setGuid($topicGuid);
					$topic->setProjectId($project->getId());
					$topic->setCreationDate($t['creation_date']);
					$topic->setCreationAuthor($this->author(is_string($t['creation_author']) ? $t['creation_author'] : null, $uid, $manages, $project));
					$this->applyFields($topic, $fields);
					if (is_int($t['modified_date'])) {
						$topic->setModifiedDate($t['modified_date']);
						$topic->setModifiedAuthor($this->author(is_string($t['modified_author']) ? $t['modified_author'] : null, $uid, $manages, $project));
					}
					$seq = $this->topics->maxSeq($project->getId()) + 1;
					$topic->setSeq($seq);
					$topic->setServerAssignedId($project->getCode() . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT));
					$topic = $this->topics->insert($topic);
					$this->storeLinks($topicGuid, $t);
					$this->topicService->event($project, $topicGuid, $uid, BcfDefaults::EVENT_CREATED, null, ['server_assigned_id' => $topic->getServerAssignedId(), 'topic_status' => $topic->getTopicStatus()]);
				}
				$nVp = 0;
				foreach ($vps['items'] as $item) {
					if ($item['present']) {
						continue;
					}
					$vp = $item['entity'];
					if ($item['snapshot'] !== null) {
						// a imagem vai antes da linha; se a transação falhar ela é removida abaixo
						$vp->setSnapshotPath($this->snapshots->saveFresh($item['snapshot'][0], $item['snapshot'][1]));
						$saved[] = $vp->getSnapshotPath();
					}
					$this->viewpoints->insert($vp);
					$nVp++;
				}
				$nCm = 0;
				foreach ($cms as $c) {
					if ($c['present']) {
						continue;
					}
					$this->comments->insert($c['entity']);
					$this->topicService->event($project, $topicGuid, $c['entity']->getAuthor(), BcfDefaults::EVENT_COMMENT, $c['entity']->getGuid(), null);
					$nCm++;
				}
				$this->topicService->event($project, $topicGuid, $uid, BcfDefaults::EVENT_IMPORTED, null, $eventValue);
				$this->db->commit();
				$this->totalComments += $nCm;
				$this->totalViewpoints += $nVp;
				return ['result' => $overwrite ? 'updated' : ($existing !== null || $foreign ? 'duplicated' : 'created'), 'guid' => $topicGuid, 'notes' => $notes, 'comments' => $nCm, 'viewpoints' => $nVp];
			} catch (Throwable $e) {
				$this->db->rollBack();
				foreach ($saved as $name) {
					$this->snapshots->delete($name);
				}
				// duas importações ou criações simultâneas leram o mesmo número sequencial: tenta de novo
				// (se o GUID do apontamento já foi criado por outra requisição não adianta repetir)
				if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION && $attempt < 5 && !$overwrite && !$this->topics->exists($topicGuid)) {
					continue;
				}
				throw $e;
			}
		}
	}

	/**
	 * Campos do apontamento já ajustados às listas da obra. Só o que o arquivo traz entra (na
	 * atualização, o que falta no arquivo fica como está).
	 *
	 * @param array<string, mixed> $t
	 * @param bool $creating false na atualização (`overwrite`): só entra o que o arquivo realmente traz,
	 *                       e um valor fora da lista deixa o campo como está (em vez de cair no padrão)
	 * @param list<string> $notes recebe os ajustes feitos, para o relatório
	 * @return array<string, mixed>
	 */
	private function fields(Project $project, string $uid, bool $manages, array $t, bool $creating, array &$notes): array {
		$ext = $this->access->extensions($project);
		$out = [];
		if ($creating || empty($t['title_missing'])) {
			$out['title'] = mb_substr(trim((string)$t['title']), 0, 255);
		}
		$type = $this->pick(is_string($t['topic_type']) ? $t['topic_type'] : null, $ext['topic_type'], 'comment', $this->l->t('type'), [], $creating, $notes);
		if ($type !== null) {
			$out['topic_type'] = $type;
		}
		$status = $this->pick(is_string($t['topic_status']) ? $t['topic_status'] : null, $ext['topic_status'], BcfDefaults::STATUS_OPEN, $this->l->t('status'), self::STATUS_ALIASES, $creating, $notes);
		if ($status !== null) {
			$out['topic_status'] = $status;
		}
		foreach (['priority' => $this->l->t('priority'), 'stage' => $this->l->t('stage')] as $key => $label) {
			// `priority` tem 32 caracteres no banco, `stage` 64
			$v = is_string($t[$key]) ? mb_substr(trim($t[$key]), 0, $key === 'priority' ? 32 : 64) : null;
			if ($v === null || $v === '') {
				continue;
			}
			if ($ext[$key] !== []) {
				$picked = $this->match($v, $ext[$key]);
				if ($picked === null) {
					$notes[] = $this->l->t('The %1$s "%2$s" is not in the project list and was left empty.', [$label, $v]);
					continue;
				}
				$v = $picked;
			}
			$out[$key] = $v;
		}
		if (is_string($t['description']) && $t['description'] !== '') {
			$out['description'] = mb_substr($t['description'], 0, 20000);
		}
		$labels = [];
		$dropped = 0;
		foreach (is_array($t['labels']) ? $t['labels'] : [] as $label) {
			if (!is_string($label) || $label === '') {
				continue;
			}
			if ($ext['topic_label'] !== [] && !in_array($label, $ext['topic_label'], true)) {
				$dropped++;
				continue;
			}
			$labels[] = $label;
		}
		if ($dropped > 0) {
			$notes[] = $this->l->n('%n label is not in the project list and was ignored.', '%n labels are not in the project list and were ignored.', $dropped);
		}
		if ($labels !== []) {
			$out['labels'] = array_values(array_unique($labels));
		}
		if (is_string($t['assigned_to']) && $t['assigned_to'] !== '') {
			// como na autoria: o e-mail do arquivo só vale para quem gerencia a obra (ou para o próprio importador)
			$user = $this->userByEmail($t['assigned_to']);
			if ($user !== null && ($manages || $user === $uid) && $this->access->isAssignable($project, $user)) {
				$out['assigned_to'] = $user;
			} else {
				$notes[] = $this->l->t('The assignee "%s" is not a participant of this project and was left empty.', [mb_substr($t['assigned_to'], 0, 80)]);
			}
		}
		if (is_int($t['due_date'])) {
			$out['due_date'] = $t['due_date'];
		}
		if (is_int($t['index']) && $t['index'] >= 0 && $t['index'] <= 1000000) {
			$out['index_no'] = $t['index'];
		}
		return $out;
	}

	/** @param array<string, mixed> $fields */
	private function applyFields(Topic $topic, array $fields): void {
		foreach ($fields as $col => $v) {
			match ($col) {
				'title' => $topic->setTitle($v),
				'topic_type' => $topic->setTopicType($v),
				'topic_status' => $topic->setTopicStatus($v),
				'priority' => $topic->setPriority($v),
				'stage' => $topic->setStage($v),
				'description' => $topic->setDescription($v),
				'labels' => $topic->setLabels($v),
				'assigned_to' => $topic->setAssignedTo($v),
				'due_date' => $topic->setDueDate($v),
				'index_no' => $topic->setIndexNo($v),
				default => null,
			};
		}
	}

	/**
	 * Valor de uma lista da obra: igual (sem diferenciar caixa, espaço e hífen) a um item da lista;
	 * senão o padrão, com um aviso.
	 *
	 * @param list<string> $list
	 * @param array<string, string> $aliases
	 * @param list<string> $notes
	 * @return ?string null (só na atualização) quando o campo deve ficar como está
	 */
	private function pick(?string $value, array $list, string $preferred, string $label, array $aliases, bool $creating, array &$notes): ?string {
		$fallback = in_array($preferred, $list, true) ? $preferred : ($list[0] ?? $preferred);
		if ($value === null || trim($value) === '') {
			return $creating ? $fallback : null;
		}
		$hit = $this->match($value, $list);
		if ($hit === null) {
			$alias = $aliases[self::norm($value)] ?? null;
			$hit = $alias !== null && in_array($alias, $list, true) ? $alias : null;
		}
		if ($hit === null) {
			if (!$creating) {
				$notes[] = $this->l->t('The %1$s "%2$s" is not in the project list; the current value was kept.', [$label, mb_substr($value, 0, 64)]);
				return null;
			}
			$notes[] = $this->l->t('The %1$s "%2$s" is not in the project list; "%3$s" was used.', [$label, mb_substr($value, 0, 64), $fallback]);
			return $fallback;
		}
		return $hit;
	}

	/** @param list<string> $list */
	private function match(string $value, array $list): ?string {
		$n = self::norm($value);
		foreach ($list as $item) {
			if (self::norm($item) === $n) {
				return $item;
			}
		}
		return null;
	}

	private static function norm(string $v): string {
		return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', '_', mb_strtolower(trim($v))), '_');
	}

	/**
	 * Pontos de vista do apontamento, prontos para gravar (entidade + imagem). Os já presentes no
	 * mesmo apontamento (atualização) são marcados e não regravados.
	 *
	 * @param array<string, mixed> $t
	 * @return array{items: list<array{entity: Viewpoint, snapshot: ?array{0: string, 1: string}, present: bool}>, map: array<string, string>}
	 */
	private function prepareViewpoints(string $uid, array $t, BcfPackage $pkg, string $topicGuid, int $already): array {
		$items = [];
		$map = [];
		$markups = [];
		foreach ($t['pdf_markups'] as $m) {
			$markups[$m['viewpoint_guid']] = $m;
		}
		$count = $already;
		foreach ($t['viewpoints'] as $v) {
			[$guid, $present] = $this->freeGuid($this->viewpoints, $v['guid'], $topicGuid);
			$map[$v['guid']] = $guid;
			if ($present) {
				continue;
			}
			if (++$count > self::MAX_VIEWPOINTS) {
				$this->warn($this->l->t('Issue "%s" has more viewpoints than the limit; the rest was ignored.', [mb_substr((string)$t['title'], 0, 80)]));
				unset($map[$v['guid']]);
				break;
			}
			$vp = new Viewpoint();
			$vp->setGuid($guid);
			$vp->setTopicGuid($topicGuid);
			$vp->setCreatedAt($this->access->now());
			$vp->setCreatedBy($uid);
			$vp->setKind(BcfDefaults::KIND_3D);
			$vp->setIndexNo(is_int($v['index']) && $v['index'] >= 0 && $v['index'] <= 1000000 ? $v['index'] : null);
			$this->fillViewpoint($vp, $v, $markups[$v['guid']] ?? null, $uid);
			$snapshot = null;
			if (is_string($v['snapshot_entry'])) {
				try {
					$bytes = $pkg->read($v['snapshot_entry'], BcfPackage::MAX_SNAPSHOT_BYTES);
				} catch (BcfImportException) {
					$bytes = null;
				}
				$type = $bytes === null ? null : SnapshotStore::typeOf($bytes);
				if ($bytes !== null && $type !== null && strlen($bytes) <= SnapshotStore::MAX_BYTES) {
					$snapshot = [$bytes, $type];
				} else {
					$this->warn($this->l->t('The image of a viewpoint is not a valid PNG or JPEG and was ignored.'));
				}
			}
			$items[] = ['entity' => $vp, 'snapshot' => $snapshot, 'present' => false];
		}
		return ['items' => $items, 'map' => $map];
	}

	/**
	 * @param array<string, mixed> $v ponto de vista lido do `.bcfv`
	 * @param ?array<string, mixed> $markup marcação de PDF do arquivo extra do app, se houver
	 */
	private function fillViewpoint(Viewpoint $vp, array $v, ?array $markup, string $uid): void {
		if ($markup !== null) {
			// o `file_id` vem de outro servidor (ou de outra obra): só vale se aponta para um arquivo que o
			// importador enxerga e que tem o nome registrado no arquivo; senão vira ponto de vista só com a imagem
			try {
				$pm = ViewpointValidator::pdfMarkup($markup['pdf_markup']);
				$node = $this->access->visibleFile($uid, $pm['file_id']);
				if ($node !== null && is_string($markup['document']) && $node->getName() === $markup['document']) {
					ViewpointValidator::assertSize($pm);
					$vp->setKind(BcfDefaults::KIND_PDF);
					$vp->setPdfMarkup($pm);
					return;
				}
			} catch (ODataException) {
			}
			$this->warn($this->l->t('A PDF markup could not be linked to a file you can see; only its image was imported.'));
		}
		$data = is_array($v['viewpoint']) ? $v['viewpoint'] : [];
		// cada parte é validada sozinha: uma parte grande demais (os componentes, em geral) não derruba a câmera
		$camera = [];
		$lines = $planes = $components = null;
		$dropped = [];
		try {
			$camera = ViewpointValidator::camera($data);
		} catch (ODataException) {
			$dropped[] = 'camera';
		}
		try {
			$lines = isset($data['lines']) ? ViewpointValidator::lines($data['lines']) : null;
		} catch (ODataException) {
			$dropped[] = 'lines';
		}
		try {
			$planes = isset($data['clipping_planes']) ? ViewpointValidator::clippingPlanes($data['clipping_planes']) : null;
		} catch (ODataException) {
			$dropped[] = 'clipping planes';
		}
		try {
			$components = isset($data['components']) ? ViewpointValidator::components($data['components']) : null;
		} catch (ODataException) {
			$dropped[] = 'components';
		}
		// o JSON total tem teto: sai primeiro o que mais pesa (componentes), a câmera fica
		try {
			ViewpointValidator::assertSize([$camera, $lines, $planes, $components]);
		} catch (ODataException) {
			$components = null;
			$dropped[] = 'components';
			try {
				ViewpointValidator::assertSize([$camera, $lines, $planes]);
			} catch (ODataException) {
				$lines = $planes = null;
				$dropped[] = 'lines, clipping planes';
			}
		}
		if ($dropped !== []) {
			$this->warn($this->l->t('A viewpoint was imported without part of its 3D data (%s).', [implode('; ', array_unique($dropped))]));
		}
		$vp->setCamera($camera === [] ? null : $camera);
		$vp->setLines($lines === [] ? null : $lines);
		$vp->setClippingPlanes($planes === [] ? null : $planes);
		$vp->setComponents($components === [] ? null : $components);
	}

	/**
	 * @param array<string, mixed> $t
	 * @param array<string, string> $vpMap GUID do arquivo → GUID gravado, dos pontos de vista deste apontamento
	 * @param list<Comment> $existing comentários que o apontamento já tem (atualização)
	 * @return list<array{entity: Comment, present: bool}>
	 */
	private function prepareComments(string $uid, bool $manages, Project $project, array $t, string $topicGuid, array $vpMap, int $already, array $existing = []): array {
		$out = [];
		$count = $already;
		// comentário sem GUID no arquivo: na atualização, o mesmo (data, autor, texto) não entra de novo
		$known = [];
		foreach ($existing as $e) {
			$known[$e->getDate() . "\0" . $e->getComment()] = true;
		}
		foreach ($t['comments'] as $c) {
			if (!is_string($c['guid']) && isset($known[((int)$c['date']) . "\0" . (string)$c['comment']])) {
				continue;
			}
			$guid = is_string($c['guid']) ? $c['guid'] : BcfDefaults::guid();
			[$guid, $present] = $this->freeGuid($this->comments, $guid, $topicGuid);
			if ($present) {
				continue;
			}
			if (++$count > self::MAX_COMMENTS) {
				$this->warn($this->l->t('Issue "%s" has more comments than the limit; the rest was ignored.', [mb_substr((string)$t['title'], 0, 80)]));
				break;
			}
			$entity = new Comment();
			$entity->setGuid($guid);
			$entity->setTopicGuid($topicGuid);
			$entity->setDate((int)$c['date']);
			$entity->setAuthor($this->author(is_string($c['author']) ? $c['author'] : null, $uid, $manages, $project));
			$entity->setComment((string)$c['comment']);
			$entity->setViewpointGuid(is_string($c['viewpoint_guid']) ? ($vpMap[$c['viewpoint_guid']] ?? null) : null);
			if (is_int($c['modified_date'])) {
				$entity->setModifiedDate($c['modified_date']);
				$entity->setModifiedAuthor($this->author(is_string($c['modified_author']) ? $c['modified_author'] : null, $uid, $manages, $project));
			}
			$out[] = ['entity' => $entity, 'present' => false];
		}
		return $out;
	}

	/**
	 * O GUID a usar: o do arquivo se está livre; um novo se existe em outro apontamento; e "já
	 * presente" se existe neste mesmo apontamento (atualização).
	 *
	 * @param CommentMapper|ViewpointMapper $mapper
	 * @return array{0: string, 1: bool}
	 */
	private function freeGuid(CommentMapper|ViewpointMapper $mapper, string $guid, string $topicGuid): array {
		try {
			$found = $mapper->findByGuid($guid);
		} catch (DoesNotExistException) {
			return [$guid, false];
		}
		return $found->getTopicGuid() === $topicGuid ? [$guid, true] : [BcfDefaults::guid(), false];
	}

	/**
	 * Autor gravado. Só vira usuário do Nextcloud o e-mail de um participante ativo da obra, e só se
	 * o importador gerencia a obra ou é a própria pessoa; o resto fica como texto `bcf:<texto>`.
	 */
	private function author(?string $text, string $uid, bool $manages, Project $project): string {
		if ($text === null || trim($text) === '') {
			return $uid;
		}
		$key = ($manages ? 'm:' : 'u:') . $text;
		if (isset($this->authorCache[$key])) {
			return $this->authorCache[$key];
		}
		$user = $this->userByEmail($text);
		if ($user !== null && ($manages || $user === $uid) && $this->access->isAssignable($project, $user)) {
			return $this->authorCache[$key] = $user;
		}
		return $this->authorCache[$key] = 'bcf:' . mb_substr(trim($text), 0, self::AUTHOR_COLUMN - 4);
	}

	/** O uid se o texto é o e-mail de exatamente uma conta; senão null. */
	private function userByEmail(string $text): ?string {
		if (!str_contains($text, '@')) {
			return null;
		}
		$found = $this->users->getByEmail(trim($text));
		return count($found) === 1 ? $found[0]->getUID() : null;
	}

	/**
	 * Arquivos e referências de documento do apontamento novo. Como o `file_id` de outro servidor não
	 * vale aqui, ficam só o nome, o projeto IFC e a referência em texto.
	 *
	 * @param array<string, mixed> $t
	 */
	private function storeLinks(string $topicGuid, array $t): void {
		foreach (array_slice($t['files'], 0, 50) as $f) {
			$row = new TopicFile();
			$row->setTopicGuid($topicGuid);
			$row->setFileId(null);
			$row->setIfcProject($f['ifc_project']);
			$row->setFilename($f['filename']);
			$row->setReference($f['reference']);
			$row->setDate($f['date']);
			$this->files->insert($row);
		}
		foreach (array_slice($t['document_references'], 0, 50) as $r) {
			if ($r['url'] === null && $r['description'] === null) {
				continue;
			}
			$row = new DocRef();
			$row->setGuid(BcfDefaults::guid());
			$row->setTopicGuid($topicGuid);
			$row->setFileId(null);
			$row->setUrl($r['url']);
			$row->setDescription($r['description']);
			$this->docRefs->insert($row);
		}
	}

	/**
	 * Ligações entre apontamentos, depois que todos foram gravados: só entre apontamentos desta obra
	 * (os do próprio arquivo, pelo GUID final, ou os que já existiam).
	 *
	 * @param list<array<string, mixed>> $parsed
	 * @param array<string, string> $finalGuid GUID do arquivo → GUID gravado
	 */
	private function link(Project $project, array $parsed, array $finalGuid): void {
		foreach ($parsed as $t) {
			$from = $finalGuid[$t['guid']] ?? null;
			if ($from === null || !is_array($t['related'])) {
				continue;
			}
			foreach ($t['related'] as $other) {
				$to = $finalGuid[$other] ?? $other;
				if (!is_string($to) || $to === $from || !$this->topics->exists($to)) {
					continue;
				}
				try {
					if ($this->topics->findByGuid($to)->getProjectId() !== $project->getId()) {
						continue;
					}
					$a = min($from, $to);
					$b = max($from, $to);
					foreach ($this->related->findAnyDirection($a) as $r) {
						if ($r->getTopicGuid() === $a && $r->getRelatedGuid() === $b) {
							continue 2;
						}
					}
					$r = new RelatedTopic();
					$r->setTopicGuid($a);
					$r->setRelatedGuid($b);
					$this->related->insert($r);
				} catch (Throwable $e) {
					$this->logger->info('bimcde: ligação BCF ignorada', ['app' => 'bimcde', 'exception' => $e]);
				}
			}
		}
	}

	private function warn(string $message): void {
		if (count($this->warnings) < self::MAX_WARNINGS) {
			$this->warnings[] = $message;
		}
	}
}
