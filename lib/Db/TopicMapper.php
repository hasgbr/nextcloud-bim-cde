<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\MultipleObjectsReturnedException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_topics`.
 *
 * @template-extends QBMapper<Topic>
 */
class TopicMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_topics', Topic::class);
	}

	/**
	 * @throws DoesNotExistException se não existe
	 * @throws MultipleObjectsReturnedException nunca, em tese (índice único)
	 */
	public function findByGuid(string $guid): Topic {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('guid', $qb->createNamedParameter($guid)));
		return $this->findEntity($qb);
	}

	/** Já existe um apontamento (de qualquer obra) com este GUID? */
	public function exists(string $guid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*'))->from($this->getTableName())
			->where($qb->expr()->eq('guid', $qb->createNamedParameter($guid)));
		$r = $qb->executeQuery();
		$n = (int)$r->fetchOne();
		$r->closeCursor();
		return $n > 0;
	}

	/** @return list<Topic> apontamentos da obra, do mais recente ao mais antigo */
	public function findByProject(int $projectId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * Apontamentos abertos, com responsável e prazo de `$since` (inclusive) até `$horizon` (exclusive), em ordem de id (páginas por `$afterId`):
	 * o que o job diário de prazos precisa olhar (etapa 4.4).
	 *
	 * @return list<Topic>
	 */
	public function findDueBetween(int $since, int $horizon, int $afterId, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->isNotNull('due_date'))
			->andWhere($qb->expr()->gte('due_date', $qb->createNamedParameter($since, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->lt('due_date', $qb->createNamedParameter($horizon, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNotNull('assigned_to'))
			->andWhere($qb->expr()->notIn('topic_status', $qb->createNamedParameter(['resolved', 'closed'], IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->gt('id', $qb->createNamedParameter($afterId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Apontamentos abertos atribuídos a uma pessoa: até `$limit` com prazo (os mais atrasados primeiro) e até
	 * `$limit` sem prazo (os mais recentes). O chamador filtra por acesso e ordena por urgência.
	 *
	 * @return list<Topic>
	 */
	public function findOpenAssignedTo(string $uid, int $limit): array {
		$base = function () use ($uid) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->eq('assigned_to', $qb->createNamedParameter($uid)))
				->andWhere($qb->expr()->notIn('topic_status', $qb->createNamedParameter(['resolved', 'closed'], IQueryBuilder::PARAM_STR_ARRAY)));
			return $qb;
		};
		// com prazo, do mais antigo (o mais atrasado) para o mais novo; sem prazo, os mais recentes.
		// Duas consultas: a ordem dos nulos varia entre os bancos.
		$withDue = $base();
		$withDue->andWhere($withDue->expr()->isNotNull('due_date'))->orderBy('due_date', 'ASC')->addOrderBy('id', 'DESC')->setMaxResults($limit);
		$noDue = $base();
		$noDue->andWhere($noDue->expr()->isNull('due_date'))->orderBy('id', 'DESC')->setMaxResults($limit);
		return [...$this->findEntities($withDue), ...$this->findEntities($noDue)];
	}

	/** Maior número sequencial já usado na obra (0 se não há apontamentos). */
	public function maxSeq(int $projectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->max('seq'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}

	/**
	 * Busca da lista: condições já validadas por `ODataQuery` (os nomes de campo vêm de lista fechada
	 * e os valores sempre vão como parâmetros).
	 *
	 * @param list<array{field: string, op: string, value: string|int|null}> $conditions
	 * @param list<array{field: string, dir: string}> $order
	 * @param ?int $limit null = sem limite (usado quando há filtro de rótulos, aplicado em PHP)
	 * @return list<Topic>
	 */
	public function search(int $projectId, array $conditions, array $order, ?int $limit, int $offset = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName());
		$this->applyQuery($qb, $projectId, $conditions, $order);
		if ($limit !== null) {
			$qb->setMaxResults($limit)->setFirstResult($offset);
		}
		return $this->findEntities($qb);
	}

	/**
	 * Só GUID e rótulos de todos os que atendem às condições, na ordem pedida. Serve ao filtro por
	 * rótulo (coluna JSON, aplicado em PHP) sem carregar descrições e demais campos de todos.
	 *
	 * @param list<array{field: string, op: string, value: string|int|null}> $conditions
	 * @param list<array{field: string, dir: string}> $order
	 * @return list<array{guid: string, labels: list<string>}>
	 */
	public function searchLabels(int $projectId, array $conditions, array $order, int $max): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('guid', 'labels')->from($this->getTableName());
		$this->applyQuery($qb, $projectId, $conditions, $order);
		$qb->setMaxResults($max + 1);
		$res = $qb->executeQuery();
		$out = [];
		while (($row = $res->fetch()) !== false) {
			$labels = is_string($row['labels']) ? json_decode($row['labels'], true) : null;
			$out[] = ['guid' => (string)$row['guid'], 'labels' => is_array($labels) ? array_values(array_filter($labels, 'is_string')) : []];
		}
		$res->closeCursor();
		return $out;
	}

	/**
	 * Os apontamentos da obra com estes GUIDs, na mesma ordem da lista recebida.
	 *
	 * @param list<string> $guids
	 * @return list<Topic>
	 */
	public function findByGuids(int $projectId, array $guids): array {
		if ($guids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('guid', $qb->createNamedParameter($guids, IQueryBuilder::PARAM_STR_ARRAY)));
		$byGuid = [];
		foreach ($this->findEntities($qb) as $t) {
			$byGuid[$t->getGuid()] = $t;
		}
		$out = [];
		foreach ($guids as $g) {
			if (isset($byGuid[$g])) {
				$out[] = $byGuid[$g];
			}
		}
		return $out;
	}

	/**
	 * @param list<array{field: string, op: string, value: string|int|null}> $conditions
	 * @param list<array{field: string, dir: string}> $order
	 */
	private function applyQuery(IQueryBuilder $qb, int $projectId, array $conditions, array $order): void {
		$qb->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		foreach ($conditions as $c) {
			$field = $c['field'];
			if ($c['value'] === null) {
				$qb->andWhere($c['op'] === 'eq' ? $qb->expr()->isNull($field) : $qb->expr()->isNotNull($field));
				continue;
			}
			$type = is_int($c['value']) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR;
			$param = $qb->createNamedParameter($c['value'], $type);
			$qb->andWhere(match ($c['op']) {
				'eq' => $qb->expr()->eq($field, $param),
				'ne' => $qb->expr()->orX($qb->expr()->neq($field, $param), $qb->expr()->isNull($field)),
				'gt' => $qb->expr()->gt($field, $param),
				'ge' => $qb->expr()->gte($field, $param),
				'lt' => $qb->expr()->lt($field, $param),
				default => $qb->expr()->lte($field, $param),
			});
		}
		foreach ($order as $o) {
			$qb->addOrderBy($o['field'], $o['dir'] === 'DESC' ? 'DESC' : 'ASC');
		}
		$qb->addOrderBy('id', 'DESC');
	}
}
