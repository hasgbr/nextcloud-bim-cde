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
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_viewpoints`.
 *
 * @template-extends QBMapper<Viewpoint>
 */
class ViewpointMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_viewpoints', Viewpoint::class);
	}

	/**
	 * @throws DoesNotExistException se não existe
	 * @throws MultipleObjectsReturnedException nunca, em tese (índice único)
	 */
	public function findByGuid(string $guid): Viewpoint {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('guid', $qb->createNamedParameter($guid)));
		return $this->findEntity($qb);
	}

	/** @return list<Viewpoint> registros do apontamento, por id */
	public function findByTopic(string $topicGuid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('topic_guid', $qb->createNamedParameter($topicGuid)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/** Remove os registros do apontamento (exclusão em cascata feita pelo serviço). */
	public function deleteByTopic(string $topicGuid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('topic_guid', $qb->createNamedParameter($topicGuid)));
		return $qb->executeStatement();
	}
}
