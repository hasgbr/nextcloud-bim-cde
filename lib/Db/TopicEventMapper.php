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
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_topic_events`.
 *
 * @template-extends QBMapper<TopicEvent>
 */
class TopicEventMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_topic_events', TopicEvent::class);
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function update(Entity $entity): Entity {
		throw new LogicException('bimcde_topic_events é somente inserção');
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function delete(Entity $entity): Entity {
		throw new LogicException('bimcde_topic_events é somente inserção');
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function insertOrUpdate(Entity $entity): Entity {
		throw new LogicException('bimcde_topic_events é somente inserção');
	}

	/** @return list<TopicEvent> histórico do apontamento, do mais antigo ao mais recente */
	public function findByTopic(string $topicGuid): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('topic_guid', $qb->createNamedParameter($topicGuid)))
			->orderBy('date', 'ASC')->addOrderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
