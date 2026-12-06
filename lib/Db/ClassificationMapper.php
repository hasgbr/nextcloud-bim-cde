<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_classifications`.
 *
 * @template-extends QBMapper<Classification>
 */
class ClassificationMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_classifications', Classification::class);
	}

	/**
	 * Itens cujo código ou descrição contém `$query` (sem diferenciar caixa), os códigos que *começam* pelo
	 * texto primeiro. Sem texto, os primeiros por código.
	 *
	 * @return list<Classification>
	 */
	public function search(int $projectId, string $query, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('code', 'ASC')->setMaxResults($limit);
		$query = trim($query);
		if ($query !== '') {
			$like = '%' . $this->db->escapeLikeParameter($query) . '%';
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->iLike('code', $qb->createNamedParameter($like)),
				$qb->expr()->iLike('description', $qb->createNamedParameter($like)),
			));
		}
		return $this->findEntities($qb);
	}

	public function exists(int $projectId, string $code): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('code', $qb->createNamedParameter($code)));
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n > 0;
	}

	public function countByProject(int $projectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}

	/** Remove toda a tabela da obra. @return int itens removidos */
	public function deleteByProject(int $projectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}
}
