<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_related_topics`.
 *
 * @template-extends QBMapper<RelatedTopic>
 */
class RelatedTopicMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_related_topics', RelatedTopic::class);
	}

	/** @return list<RelatedTopic> registros do apontamento, por id */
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

	/** Remove todas as ligações do apontamento, em qualquer sentido (inclusive as criadas a partir de outro). */
	public function deleteAnyDirection(string $topicGuid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('topic_guid', $qb->createNamedParameter($topicGuid)),
				$qb->expr()->eq('related_guid', $qb->createNamedParameter($topicGuid)),
			));
		return $qb->executeStatement();
	}

	/** @return list<RelatedTopic> ligações nos dois sentidos que envolvem o apontamento */
	public function findAnyDirection(string $topicGuid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->orX(
				$qb->expr()->eq('topic_guid', $qb->createNamedParameter($topicGuid)),
				$qb->expr()->eq('related_guid', $qb->createNamedParameter($topicGuid)),
			));
		return $this->findEntities($qb);
	}
}
