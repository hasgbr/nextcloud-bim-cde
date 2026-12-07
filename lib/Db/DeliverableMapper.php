<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_deliverables`.
 *
 * @template-extends QBMapper<Deliverable>
 */
class DeliverableMapper extends QBMapper {
	public const MAX_PER_PROJECT = 5000;

	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_deliverables', Deliverable::class);
	}

	/** @throws DoesNotExistException */
	public function find(int $projectId, int $id): Deliverable {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Entregáveis da obra por data prevista e depois por ID.
	 *
	 * @param list<int>|null $teamIds só destas equipes; nulo = todas
	 * @return list<Deliverable>
	 */
	public function findByProject(int $projectId, ?array $teamIds = null): array {
		if ($teamIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('due_date', 'ASC')->addOrderBy('container_code', 'ASC')
			->setMaxResults(self::MAX_PER_PROJECT);
		if ($teamIds !== null) {
			$qb->andWhere($qb->expr()->in('team_id', $qb->createNamedParameter($teamIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		return $this->findEntities($qb);
	}

	/** @throws DoesNotExistException */
	public function findByCode(int $projectId, string $code, string $targetState): Deliverable {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('container_code', $qb->createNamedParameter($code)))
			->andWhere($qb->expr()->eq('target_state', $qb->createNamedParameter($targetState)));
		return $this->findEntity($qb);
	}

	public function countByProject(int $projectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		return (int)$qb->executeQuery()->fetchOne();
	}
}
