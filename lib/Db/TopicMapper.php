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
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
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
		if ($limit !== null) {
			$qb->setMaxResults($limit)->setFirstResult($offset);
		}
		return $this->findEntities($qb);
	}
}
