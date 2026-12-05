<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use LogicException;
use OCP\AppFramework\Db\Entity;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_audit`. **Somente inserção**: `update`, `delete` e `insertOrUpdate`
 * lançam LogicException, porque a trilha de auditoria não pode ser alterada pelo app (ISO 19650-5).
 *
 * @template-extends QBMapper<AuditEntry>
 */
class AuditEntryMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_audit', AuditEntry::class);
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function update(Entity $entity): Entity {
		throw new LogicException('bimcde_audit é somente inserção');
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function delete(Entity $entity): Entity {
		throw new LogicException('bimcde_audit é somente inserção');
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function insertOrUpdate(Entity $entity): Entity {
		throw new LogicException('bimcde_audit é somente inserção');
	}

	/** @return list<AuditEntry> registros da obra, do mais recente para o mais antigo */
	public function findByProject(int $projectId, int $limit = 50, int $offset = 0): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')
			->setMaxResults($limit)->setFirstResult($offset);
		return $this->findEntities($qb);
	}

	/** Total de registros da obra (paginação). */
	public function countByProject(int $projectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}
}
