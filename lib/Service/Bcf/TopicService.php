<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service\Bcf;

use OCA\BimCde\Db\CommentMapper;
use OCA\BimCde\Db\DocRef;
use OCA\BimCde\Db\DocRefMapper;
use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\RelatedTopic;
use OCA\BimCde\Db\RelatedTopicMapper;
use OCA\BimCde\Db\Topic;
use OCA\BimCde\Db\TopicEvent;
use OCA\BimCde\Db\TopicEventMapper;
use OCA\BimCde\Db\TopicFile;
use OCA\BimCde\Db\TopicFileMapper;
use OCA\BimCde\Db\TopicMapper;
use OCA\BimCde\Db\ViewpointMapper;
use OCA\BimCde\Event\EventBus;
use OCA\BimCde\Event\TopicAssigned;
use OCA\BimCde\Event\TopicCreated;
use OCA\BimCde\Event\TopicStatusChanged;
use OCA\BimCde\Exception\AccessDeniedException;
use OCA\BimCde\Exception\ODataException;
use OCA\BimCde\Exception\ProjectException;
use OCA\BimCde\Model\BcfDefaults;
use OCA\BimCde\Service\AuditService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\DB\Exception as DbException;
use OCP\IDBConnection;
use OCP\IL10N;

/**
 * Apontamentos de uma obra (etapa 3.2): criar, listar com filtro OData, ler, alterar, excluir, e
 * seus arquivos, referências de documento, ligações e histórico.
 *
 * Toda operação começa em `BcfAccess::policy` (participante com papel diferente de leitor) e o
 * apontamento é sempre procurado **dentro da obra** da rota, então um GUID de outra obra dá "não
 * encontrado". As mensagens de erro (`ProjectException`) já saem traduzidas.
 */
class TopicService {
	private const MAX_TITLE = 255;
	private const MAX_DESCRIPTION = 20000;
	private const MAX_LABELS = 20;
	private const MAX_LINKS = 50;
	/** Teto de apontamentos examinados no filtro por rótulo (só GUID e rótulos entram na memória). */
	public const MAX_LABEL_SCAN = 20000;

	public function __construct(
		private readonly TopicMapper $topics,
		private readonly TopicFileMapper $files,
		private readonly DocRefMapper $docRefs,
		private readonly RelatedTopicMapper $related,
		private readonly TopicEventMapper $events,
		private readonly CommentMapper $comments,
		private readonly ViewpointMapper $viewpoints,
		private readonly SnapshotStore $snapshots,
		private readonly BcfAccess $access,
		private readonly AuditService $audit,
		private readonly EventBus $bus,
		private readonly IDBConnection $db,
		private readonly IL10N $l,
	) {
	}

	/**
	 * Lista da obra, com o subconjunto OData.
	 *
	 * @param array{filter?: ?string, orderby?: ?string, top?: ?string, skip?: ?string} $query
	 * @return list<array<string, mixed>>
	 * @throws AccessDeniedException
	 * @throws ProjectException consulta inválida
	 */
	public function list(Project $project, string $uid, array $query, bool $withAuthorization): array {
		$policy = $this->access->policy($project, $uid);
		try {
			$filter = ODataQuery::parseFilter($query['filter'] ?? null);
			$order = ODataQuery::parseOrderBy($query['orderby'] ?? null);
			$top = ODataQuery::top($query['top'] ?? null);
			$skip = ODataQuery::skip($query['skip'] ?? null);
		} catch (ODataException $e) {
			throw new ProjectException($this->l->t('Invalid query: %s', [$e->getMessage()]), ProjectException::INVALID, $e);
		}
		$conditions = array_map(static fn (array $c): array => ['op' => $c['op']] + $c, $filter['conditions']);
		$labels = $filter['labels'];
		if ($labels === []) {
			$rows = $this->topics->search($project->getId(), $conditions, $order, $top, $skip);
		} else {
			// rótulos ficam em JSON: filtra em PHP só GUID e rótulos (leve) e carrega completos só os da página
			$all = $this->topics->searchLabels($project->getId(), $conditions, $order, self::MAX_LABEL_SCAN);
			if (count($all) > self::MAX_LABEL_SCAN) {
				throw new ProjectException($this->l->t('Too many issues match; narrow the filter before filtering by label.'), ProjectException::INVALID);
			}
			$all = array_filter($all, static fn (array $r): bool => array_diff($labels, $r['labels']) === []);
			$guids = array_map(static fn (array $r): string => $r['guid'], array_slice(array_values($all), $skip, $top));
			$rows = $this->topics->findByGuids($project->getId(), $guids);
		}
		$out = [];
		foreach ($rows as $t) {
			$item = BcfSerializer::topic($t);
			if ($withAuthorization) {
				$item['authorization'] = ['topic_actions' => $policy->topicActions($t->getCreationAuthor(), $t->getAssignedTo())];
			}
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * @return array<string, mixed> o apontamento com arquivos, referências e ligações
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function get(Project $project, string $uid, string $guid, bool $withAuthorization): array {
		$policy = $this->access->policy($project, $uid);
		$t = $this->find($project, $guid);
		$out = BcfSerializer::topic($t);
		$out['files'] = $this->filesOf($uid, $guid);
		$out['document_references'] = $this->docRefsOf($uid, $guid);
		$out['related_topics'] = $this->relatedOf($project, $guid);
		if ($withAuthorization) {
			$out['authorization'] = ['topic_actions' => $policy->topicActions($t->getCreationAuthor(), $t->getAssignedTo())];
		}
		return $out;
	}

	/**
	 * @param array<mixed> $in
	 * @return array<string, mixed>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function create(Project $project, string $uid, array $in): array {
		$policy = $this->access->policy($project, $uid);
		if (!$policy->canCreate()) {
			throw new AccessDeniedException('Cannot create issues');
		}
		$fields = $this->fields($project, $in, true);
		$guid = BcfDefaults::guid();
		if (isset($in['guid'])) {
			if (!is_string($in['guid']) || !BcfDefaults::isGuid($in['guid'])) {
				throw new ProjectException($this->l->t('Invalid GUID.'), ProjectException::INVALID);
			}
			$guid = $in['guid'];
		}
		$now = $this->access->now();
		$topic = new Topic();
		$topic->setGuid($guid);
		$topic->setProjectId($project->getId());
		$topic->setCreationDate($now);
		$topic->setCreationAuthor($uid);
		$this->apply($topic, $fields);
		$files = isset($in['files']) ? $this->normalizeFiles($uid, $in['files']) : [];
		$refs = isset($in['document_references']) ? $this->normalizeDocRefs($uid, $in['document_references']) : [];

		// Uma violação de unicidade aborta a transação no PostgreSQL; por isso cada tentativa tem a
		// sua. A colisão pode ser do GUID enviado pelo cliente (409) ou do número sequencial, quando
		// duas criações simultâneas leram o mesmo máximo (tenta de novo com o próximo).
		for ($attempt = 0;; $attempt++) {
			if (isset($in['guid']) && $this->topics->exists($guid)) {
				throw new ProjectException($this->l->t('An issue with this GUID already exists.'), ProjectException::CONFLICT);
			}
			$this->db->beginTransaction();
			try {
				$seq = $this->topics->maxSeq($project->getId()) + 1;
				$topic->setSeq($seq);
				$topic->setServerAssignedId($project->getCode() . '-' . str_pad((string)$seq, 4, '0', STR_PAD_LEFT));
				$topic = $this->topics->insert($topic);
				$this->storeFiles($guid, $files);
				$this->storeDocRefs($guid, $refs);
				$this->event($project, $guid, $uid, BcfDefaults::EVENT_CREATED, null, ['server_assigned_id' => $topic->getServerAssignedId(), 'topic_status' => $topic->getTopicStatus()]);
				$this->db->commit();
				break;
			} catch (\Throwable $e) {
				$this->db->rollBack();
				if ($e instanceof DbException && $e->getReason() === DbException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
					if (isset($in['guid']) && $this->topics->exists($guid)) {
						throw new ProjectException($this->l->t('An issue with this GUID already exists.'), ProjectException::CONFLICT, $e);
					}
					if ($attempt < 5) {
						continue;
					}
				}
				throw $e;
			}
		}
		$this->audit->log($project->getId(), $uid, 'topic.created', 'topic', $guid, ['server_assigned_id' => $topic->getServerAssignedId()]);
		$this->bus->publish(new TopicCreated(...$this->eventArgs($project, $uid, $topic)));
		if ($topic->getAssignedTo() !== null) {
			$this->bus->publish(new TopicAssigned(...$this->eventArgs($project, $uid, $topic), previous: null));
		}
		return $this->get($project, $uid, $guid, true);
	}

	/**
	 * Altera os campos enviados (os ausentes ficam como estão). Quem não pode editar tudo só pode
	 * mudar o status.
	 *
	 * @param array<mixed> $in
	 * @return array<string, mixed>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function update(Project $project, string $uid, string $guid, array $in): array {
		$policy = $this->access->policy($project, $uid);
		$topic = $this->find($project, $guid);
		$fields = $this->fields($project, $in, false, $topic);
		$before = BcfSerializer::topic($topic);
		$this->apply($topic, $fields);
		$changed = [];
		foreach (BcfSerializer::topic($topic) as $k => $v) {
			if ($before[$k] !== $v) {
				$changed[$k] = ['from' => $before[$k], 'to' => $v];
			}
		}
		// a permissão vale para o que **mudou** (um cliente pode reenviar o objeto inteiro com os mesmos valores)
		$allowed = array_keys($changed) === ['topic_status']
			? $policy->canChangeStatus($topic->getCreationAuthor(), $topic->getAssignedTo())
			: $policy->canEditTopic($topic->getCreationAuthor());
		if ($changed !== [] && !$allowed) {
			throw new AccessDeniedException('Cannot edit this issue');
		}
		if ($changed !== []) {
			$topic->setModifiedDate($this->access->now());
			$topic->setModifiedAuthor($uid);
			$this->db->beginTransaction();
			try {
				$this->topics->update($topic);
				if (isset($changed['topic_status'])) {
					$this->event($project, $guid, $uid, BcfDefaults::EVENT_STATUS, null, $changed['topic_status']);
				}
				if (isset($changed['assigned_to'])) {
					$this->event($project, $guid, $uid, BcfDefaults::EVENT_ASSIGNED, null, $changed['assigned_to']);
				}
				$others = array_diff(array_keys($changed), ['topic_status', 'assigned_to']);
				if ($others !== []) {
					$this->event($project, $guid, $uid, BcfDefaults::EVENT_UPDATED, null, ['fields' => array_values($others)]);
				}
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			if (isset($changed['topic_status'])) {
				$this->bus->publish(new TopicStatusChanged(...$this->eventArgs($project, $uid, $topic), from: (string)$changed['topic_status']['from'], to: (string)$changed['topic_status']['to']));
			}
			if (isset($changed['assigned_to']) && $topic->getAssignedTo() !== null) {
				$this->bus->publish(new TopicAssigned(...$this->eventArgs($project, $uid, $topic), previous: $changed['assigned_to']['from']));
			}
		}
		return $this->get($project, $uid, $guid, true);
	}

	/**
	 * Exclui o apontamento e tudo o que pertence a ele (só `admin`). O histórico também sai: ele
	 * não faz sentido sem o apontamento; a exclusão fica na auditoria da obra.
	 *
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function delete(Project $project, string $uid, string $guid): void {
		$policy = $this->access->policy($project, $uid);
		$topic = $this->find($project, $guid);
		if (!$policy->canDeleteTopic()) {
			throw new AccessDeniedException('Cannot delete issues');
		}
		$snapshotNames = array_map(static fn ($v) => $v->getSnapshotPath(), $this->viewpoints->findByTopic($guid));
		$this->db->beginTransaction();
		try {
			foreach ([$this->viewpoints, $this->comments, $this->files, $this->docRefs] as $mapper) {
				$mapper->deleteByTopic($guid);
			}
			$this->related->deleteAnyDirection($guid);
			$this->deleteEvents($guid);
			$this->topics->delete($topic);
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
		foreach ($snapshotNames as $name) {
			$this->snapshots->delete($name);
		}
		$this->audit->log($project->getId(), $uid, 'topic.deleted', 'topic', $guid, ['server_assigned_id' => $topic->getServerAssignedId()]);
	}

	/**
	 * Substitui a lista de arquivos do apontamento.
	 *
	 * @param mixed $files
	 * @return list<array<string, mixed>>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function setFiles(Project $project, string $uid, string $guid, mixed $files): array {
		$topic = $this->editable($project, $uid, $guid);
		$normalized = $this->normalizeFiles($uid, $files);
		$this->transaction(function () use ($guid, $normalized): void {
			$this->files->deleteByTopic($guid);
			$this->storeFiles($guid, $normalized);
		});
		$this->touch($project, $topic, $uid, BcfDefaults::EVENT_FILE, ['count' => count($normalized)]);
		return $this->filesOf($uid, $guid);
	}

	/**
	 * @param mixed $refs
	 * @return list<array<string, mixed>>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function setDocumentReferences(Project $project, string $uid, string $guid, mixed $refs): array {
		$topic = $this->editable($project, $uid, $guid);
		$normalized = $this->normalizeDocRefs($uid, $refs);
		$this->transaction(function () use ($guid, $normalized): void {
			$this->docRefs->deleteByTopic($guid);
			$this->storeDocRefs($guid, $normalized);
		});
		$this->touch($project, $topic, $uid, BcfDefaults::EVENT_FILE, ['document_references' => count($normalized)]);
		return $this->docRefsOf($uid, $guid);
	}

	/**
	 * @param mixed $guids
	 * @return list<array{related_topic_guid: string}>
	 * @throws AccessDeniedException
	 * @throws ProjectException
	 */
	public function setRelated(Project $project, string $uid, string $guid, mixed $guids): array {
		$topic = $this->editable($project, $uid, $guid);
		if (!is_array($guids) || !array_is_list($guids) || count($guids) > self::MAX_LINKS) {
			throw new ProjectException($this->l->t('Invalid list of related issues.'), ProjectException::INVALID);
		}
		$wanted = [];
		foreach ($guids as $g) {
			$g = is_array($g) ? ($g['related_topic_guid'] ?? null) : $g;
			if (!is_string($g) || !BcfDefaults::isGuid($g) || $g === $guid) {
				throw new ProjectException($this->l->t('Invalid list of related issues.'), ProjectException::INVALID);
			}
			$this->find($project, $g);
			$wanted[$g] = true;
		}
		// a ligação é simétrica: cada par é gravado numa ordem fixa (menor GUID primeiro), então existe
		// uma única linha por par e quem edita este apontamento também desfaz ligações feitas a partir do outro
		$this->transaction(function () use ($guid, $wanted): void {
			$this->related->deleteAnyDirection($guid);
			foreach (array_keys($wanted) as $g) {
				$r = new RelatedTopic();
				$r->setTopicGuid(min($guid, $g));
				$r->setRelatedGuid(max($guid, $g));
				$this->related->insert($r);
			}
		});
		$this->touch($project, $topic, $uid, BcfDefaults::EVENT_RELATED, ['count' => count($wanted)]);
		return $this->relatedOf($project, $guid);
	}

	/**
	 * Histórico do apontamento, do mais antigo ao mais recente.
	 *
	 * @return list<array<string, mixed>>
	 * @throws AccessDeniedException
	 * @throws ProjectException NOT_FOUND
	 */
	public function events(Project $project, string $uid, string $guid): array {
		$this->access->policy($project, $uid);
		$this->find($project, $guid);
		return array_map(BcfSerializer::event(...), $this->events->findByTopic($guid));
	}

	/**
	 * Argumentos comuns dos eventos de apontamento (ordem do construtor de `TopicEvent`).
	 *
	 * @return array{projectId: int, projectCode: string, actor: ?string, topicGuid: string, serverAssignedId: string, title: string, creationAuthor: string, assignedTo: ?string}
	 */
	public function eventArgs(Project $project, ?string $actor, Topic $topic): array {
		return [
			'projectId' => $project->getId(),
			'projectCode' => $project->getCode(),
			'actor' => $actor,
			'topicGuid' => $topic->getGuid(),
			'serverAssignedId' => $topic->getServerAssignedId(),
			'title' => $topic->getTitle(),
			'creationAuthor' => $topic->getCreationAuthor(),
			'assignedTo' => $topic->getAssignedTo(),
		];
	}

	/**
	 * O apontamento da obra (NOT_FOUND também para um GUID de outra obra).
	 *
	 * @throws ProjectException NOT_FOUND
	 */
	public function find(Project $project, string $guid): Topic {
		if (!BcfDefaults::isGuid($guid)) {
			throw new ProjectException($this->l->t('Issue not found.'), ProjectException::NOT_FOUND);
		}
		try {
			$t = $this->topics->findByGuid($guid);
		} catch (DoesNotExistException $e) {
			throw new ProjectException($this->l->t('Issue not found.'), ProjectException::NOT_FOUND, $e);
		}
		if ($t->getProjectId() !== $project->getId()) {
			throw new ProjectException($this->l->t('Issue not found.'), ProjectException::NOT_FOUND);
		}
		return $t;
	}

	/** Registra um evento do histórico. Usado também pelos serviços de comentário e ponto de vista. */
	public function event(Project $project, string $topicGuid, string $author, string $type, ?string $commentGuid, ?array $value): void {
		$e = new TopicEvent();
		$e->setProjectId($project->getId());
		$e->setTopicGuid($topicGuid);
		$e->setCommentGuid($commentGuid);
		$e->setDate($this->access->now());
		$e->setAuthor($author);
		$e->setType($type);
		$e->setValue($value);
		$this->events->insert($e);
	}

	/** Edição completa exigida (arquivos, referências, ligações). */
	private function editable(Project $project, string $uid, string $guid): Topic {
		$policy = $this->access->policy($project, $uid);
		$topic = $this->find($project, $guid);
		if (!$policy->canEditTopic($topic->getCreationAuthor())) {
			throw new AccessDeniedException('Cannot edit this issue');
		}
		return $topic;
	}

	private function touch(Project $project, Topic $topic, string $uid, string $eventType, array $value): void {
		$topic->setModifiedDate($this->access->now());
		$topic->setModifiedAuthor($uid);
		$this->topics->update($topic);
		$this->event($project, $topic->getGuid(), $uid, $eventType, null, $value);
	}

	private function deleteEvents(string $guid): void {
		// o mapper de histórico recusa delete de entidade; a exclusão do apontamento inteiro é a exceção
		$qb = $this->db->getQueryBuilder();
		$qb->delete('bimcde_topic_events')->where($qb->expr()->eq('topic_guid', $qb->createNamedParameter($guid)))->executeStatement();
	}

	/**
	 * Valida os campos enviados; devolve só os presentes (coluna → valor), já normalizados.
	 *
	 * @param array<mixed> $in
	 * @return array<string, mixed>
	 * @throws ProjectException
	 */
	private function fields(Project $project, array $in, bool $creating, ?Topic $current = null): array {
		$ext = $this->access->extensions($project);
		$out = [];
		if ($creating || array_key_exists('title', $in)) {
			$title = $in['title'] ?? null;
			$title = is_string($title) ? BcfText::clean($title) : null;
			if ($title === null || $title === '' || mb_strlen($title) > self::MAX_TITLE) {
				throw new ProjectException($this->l->t('The title is required and has at most %d characters.', [self::MAX_TITLE]), ProjectException::INVALID);
			}
			$out['title'] = $title;
		}
		foreach (['topic_type' => $this->l->t('type'), 'topic_status' => $this->l->t('status')] as $key => $label) {
			if ($creating || array_key_exists($key, $in)) {
				$v = $in[$key] ?? ($creating ? ($key === 'topic_type' ? ($ext['topic_type'][0] ?? null) : ($ext['topic_status'][0] ?? null)) : null);
				// valor que já é o do apontamento não é revalidado (o administrador pode ter tirado da lista depois)
				$same = $current !== null && $v === ($key === 'topic_type' ? $current->getTopicType() : $current->getTopicStatus());
				if (!is_string($v) || (!$same && !in_array($v, $ext[$key], true))) {
					throw new ProjectException($this->l->t('Invalid %s for this project.', [$label]), ProjectException::INVALID);
				}
				$out[$key] = $v;
			}
		}
		foreach (['priority', 'stage'] as $key) {
			if (array_key_exists($key, $in)) {
				$v = $in[$key];
				if ($v === null || $v === '') {
					$out[$key] = null;
				} elseif (!is_string($v) || ($ext[$key] !== [] && !in_array($v, $ext[$key], true) && $v !== ($key === 'priority' ? $current?->getPriority() : $current?->getStage())) || mb_strlen($v) > ($key === 'priority' ? 32 : 64)) {
					throw new ProjectException($this->l->t('Invalid %s for this project.', [$key === 'priority' ? $this->l->t('priority') : $this->l->t('stage')]), ProjectException::INVALID);
				} else {
					$out[$key] = $v;
				}
			}
		}
		if (array_key_exists('description', $in)) {
			$v = $in['description'];
			if ($v !== null && (!is_string($v) || mb_strlen($v) > self::MAX_DESCRIPTION)) {
				throw new ProjectException($this->l->t('The description is too long.'), ProjectException::INVALID);
			}
			$v = $v === null ? null : BcfText::clean($v);
			$out['description'] = ($v === null || $v === '') ? null : $v;
		}
		if (array_key_exists('labels', $in)) {
			$v = $in['labels'];
			if (!is_array($v) || !array_is_list($v) || count($v) > self::MAX_LABELS) {
				throw new ProjectException($this->l->t('Invalid labels.'), ProjectException::INVALID);
			}
			$v = array_map(static fn (mixed $l): mixed => is_string($l) ? BcfText::clean($l) : $l, $v);
			foreach ($v as $label) {
				if (!is_string($label) || $label === '' || mb_strlen($label) > 64 || ($ext['topic_label'] !== [] && !in_array($label, $ext['topic_label'], true) && !in_array($label, $current?->getLabels() ?? [], true))) {
					throw new ProjectException($this->l->t('Invalid labels.'), ProjectException::INVALID);
				}
			}
			$out['labels'] = array_values(array_unique($v));
		}
		if (array_key_exists('assigned_to', $in)) {
			$v = $in['assigned_to'];
			if ($v === null || $v === '') {
				$out['assigned_to'] = null;
			} elseif (!is_string($v) || !$this->access->isAssignable($project, $v)) {
				throw new ProjectException($this->l->t('The assignee must be a participant of this project.'), ProjectException::INVALID);
			} else {
				$out['assigned_to'] = $v;
			}
		}
		if (array_key_exists('due_date', $in)) {
			$v = $in['due_date'];
			if ($v === null || $v === '') {
				$out['due_date'] = null;
			} else {
				try {
					$out['due_date'] = is_string($v) ? ODataQuery::date($v) : throw new ODataException('Invalid date');
				} catch (ODataException $e) {
					throw new ProjectException($this->l->t('Invalid due date.'), ProjectException::INVALID, $e);
				}
			}
		}
		if (array_key_exists('index', $in)) {
			$v = $in['index'];
			if ($v !== null && (!is_int($v) || $v < 0 || $v > 1000000)) {
				throw new ProjectException($this->l->t('Invalid index.'), ProjectException::INVALID);
			}
			$out['index_no'] = $v;
		}
		return $out;
	}

	/** @param array<string, mixed> $fields */
	private function apply(Topic $t, array $fields): void {
		foreach ($fields as $col => $v) {
			match ($col) {
				'title' => $t->setTitle($v),
				'topic_type' => $t->setTopicType($v),
				'topic_status' => $t->setTopicStatus($v),
				'priority' => $t->setPriority($v),
				'stage' => $t->setStage($v),
				'description' => $t->setDescription($v),
				'labels' => $t->setLabels($v),
				'assigned_to' => $t->setAssignedTo($v),
				'due_date' => $t->setDueDate($v),
				'index_no' => $t->setIndexNo($v),
				default => null,
			};
		}
	}

	/**
	 * @return list<array{file_id: ?int, ifc_project: ?string, filename: ?string, reference: ?string, date: ?int}>
	 * @throws ProjectException
	 */
	private function normalizeFiles(string $uid, mixed $files): array {
		if (!is_array($files) || !array_is_list($files) || count($files) > self::MAX_LINKS) {
			throw new ProjectException($this->l->t('Invalid list of files.'), ProjectException::INVALID);
		}
		$out = [];
		foreach ($files as $f) {
			if (!is_array($f)) {
				throw new ProjectException($this->l->t('Invalid list of files.'), ProjectException::INVALID);
			}
			$fileId = $f['file_id'] ?? null;
			$filename = isset($f['filename']) && is_string($f['filename']) ? mb_substr($f['filename'], 0, 255) : null;
			if ($fileId !== null) {
				$node = is_int($fileId) ? $this->access->visibleFile($uid, $fileId) : null;
				if ($node === null) {
					throw new ProjectException($this->l->t('File not found.'), ProjectException::INVALID);
				}
				$filename = $node->getName();
			}
			$ref = isset($f['reference']) && is_string($f['reference']) ? mb_substr($f['reference'], 0, 1024) : null;
			$ifcProject = isset($f['ifc_project']) && is_string($f['ifc_project']) ? mb_substr($f['ifc_project'], 0, 255) : null;
			$out[] = ['file_id' => $fileId, 'ifc_project' => $ifcProject, 'filename' => $filename, 'reference' => $ref, 'date' => $this->access->now()];
		}
		return $out;
	}

	/**
	 * @return list<array{file_id: ?int, url: ?string, description: ?string}>
	 * @throws ProjectException
	 */
	private function normalizeDocRefs(string $uid, mixed $refs): array {
		if (!is_array($refs) || !array_is_list($refs) || count($refs) > self::MAX_LINKS) {
			throw new ProjectException($this->l->t('Invalid list of document references.'), ProjectException::INVALID);
		}
		$out = [];
		foreach ($refs as $r) {
			if (!is_array($r)) {
				throw new ProjectException($this->l->t('Invalid list of document references.'), ProjectException::INVALID);
			}
			$fileId = $r['file_id'] ?? null;
			$url = $r['url'] ?? null;
			if (($fileId === null) === ($url === null)) {
				throw new ProjectException($this->l->t('A document reference needs either a file or a URL.'), ProjectException::INVALID);
			}
			if ($fileId !== null && (!is_int($fileId) || $this->access->visibleFile($uid, $fileId) === null)) {
				throw new ProjectException($this->l->t('File not found.'), ProjectException::INVALID);
			}
			if ($url !== null && (!is_string($url) || strlen($url) > 2000 || preg_match('#^https?://[^\s<>"\']+$#i', $url) !== 1)) {
				throw new ProjectException($this->l->t('Invalid URL.'), ProjectException::INVALID);
			}
			$desc = isset($r['description']) && is_string($r['description']) ? mb_substr($r['description'], 0, 1000) : null;
			$out[] = ['file_id' => $fileId, 'url' => $url, 'description' => $desc];
		}
		return $out;
	}

	/** @param list<array{file_id: ?int, ifc_project: ?string, filename: ?string, reference: ?string, date: ?int}> $files */
	private function storeFiles(string $guid, array $files): void {
		foreach ($files as $f) {
			$row = new TopicFile();
			$row->setTopicGuid($guid);
			$row->setFileId($f['file_id']);
			$row->setIfcProject($f['ifc_project']);
			$row->setFilename($f['filename']);
			$row->setReference($f['reference']);
			$row->setDate($f['date']);
			$this->files->insert($row);
		}
	}

	/** @param list<array{file_id: ?int, url: ?string, description: ?string}> $refs */
	private function storeDocRefs(string $guid, array $refs): void {
		foreach ($refs as $r) {
			$row = new DocRef();
			$row->setGuid(BcfDefaults::guid());
			$row->setTopicGuid($guid);
			$row->setFileId($r['file_id']);
			$row->setUrl($r['url']);
			$row->setDescription($r['description']);
			$this->docRefs->insert($row);
		}
	}

	/** Executa as escritas numa transação (tudo ou nada). @param callable():void $work */
	private function transaction(callable $work): void {
		$this->db->beginTransaction();
		try {
			$work();
			$this->db->commit();
		} catch (\Throwable $e) {
			$this->db->rollBack();
			throw $e;
		}
	}

	/** @return list<array<string, mixed>> arquivos; os que o usuário não enxerga saem sem nome (`visible` falso) */
	private function filesOf(string $uid, string $guid): array {
		$out = [];
		foreach ($this->files->findByTopic($guid) as $f) {
			$id = $f->getFileId();
			if ($id !== null && $this->access->visibleFile($uid, $id) === null) {
				$out[] = ['file_id' => null, 'visible' => false];
				continue;
			}
			$out[] = ['file_id' => $id, 'visible' => true, 'ifc_project' => $f->getIfcProject(), 'filename' => $f->getFilename(), 'reference' => $f->getReference(), 'date' => BcfSerializer::iso($f->getDate())];
		}
		return $out;
	}

	/** @return list<array<string, mixed>> */
	private function docRefsOf(string $uid, string $guid): array {
		$out = [];
		foreach ($this->docRefs->findByTopic($guid) as $r) {
			$id = $r->getFileId();
			$visible = $id === null || $this->access->visibleFile($uid, $id) !== null;
			$out[] = ['guid' => $r->getGuid(), 'file_id' => $visible ? $id : null, 'url' => $r->getUrl(), 'description' => $visible ? $r->getDescription() : null, 'visible' => $visible];
		}
		return $out;
	}

	/** @return list<array{related_topic_guid: string}> ligações nos dois sentidos, só de apontamentos que ainda existem na obra (formato oficial) */
	private function relatedOf(Project $project, string $guid): array {
		$out = [];
		foreach ($this->related->findAnyDirection($guid) as $r) {
			$other = $r->getTopicGuid() === $guid ? $r->getRelatedGuid() : $r->getTopicGuid();
			try {
				$this->find($project, $other);
				$out[$other] = true;
			} catch (ProjectException) {
			}
		}
		return array_map(static fn (string $g): array => ['related_topic_guid' => $g], array_keys($out));
	}
}
