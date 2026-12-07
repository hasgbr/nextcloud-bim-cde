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
 * Acesso à tabela `bimcde_container_revisions`. **Somente inserção**: `update`, `delete` e `insertOrUpdate`
 * lançam LogicException; o histórico de decisões não pode ser reescrito pelo app (ISO 19650-2 §5.1.7).
 *
 * @template-extends QBMapper<ContainerRevision>
 */
class ContainerRevisionMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_container_revisions', ContainerRevision::class);
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function update(Entity $entity): Entity {
		throw new LogicException('bimcde_container_revisions é somente inserção');
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function delete(Entity $entity): Entity {
		throw new LogicException('bimcde_container_revisions é somente inserção');
	}

	/** @throws LogicException sempre */
	#[\Override]
	public function insertOrUpdate(Entity $entity): Entity {
		throw new LogicException('bimcde_container_revisions é somente inserção');
	}

	/** @return list<ContainerRevision> histórico do contêiner, do mais recente para o mais antigo */
	public function findByContainer(int $containerId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('container_id', $qb->createNamedParameter($containerId, IQueryBuilder::PARAM_INT)))
			->orderBy('decided_at', 'DESC')->addOrderBy('id', 'DESC');
		return $this->findEntities($qb);
	}

	/**
	 * A decisão mais recente de cada contêiner (por tipo), numa consulta só.
	 *
	 * @param list<int> $containerIds
	 * @return array<int, ContainerRevision> por id do contêiner
	 */
	public function latestByDecision(array $containerIds, string $decision): array {
		$out = [];
		foreach (array_chunk($containerIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('container_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('decision', $qb->createNamedParameter($decision)))
				->orderBy('id', 'ASC');
			foreach ($this->findEntities($qb) as $r) {
				$out[$r->getContainerId()] = $r; // a última (maior id) vence
			}
		}
		return $out;
	}

	/**
	 * A **primeira** decisão de cada contêiner (por tipo), numa consulta só: quando o estado foi atingido pela
	 * primeira vez (o que conta para saber se uma entrega saiu no prazo).
	 *
	 * @param list<int> $containerIds
	 * @return array<int, ContainerRevision> por id do contêiner
	 */
	public function firstByDecision(array $containerIds, string $decision): array {
		$out = [];
		foreach (array_chunk($containerIds, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('*')->from($this->getTableName())
				->where($qb->expr()->in('container_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))
				->andWhere($qb->expr()->eq('decision', $qb->createNamedParameter($decision)))
				->orderBy('id', 'DESC');
			foreach ($this->findEntities($qb) as $r) {
				$out[$r->getContainerId()] = $r; // a última lida (menor id) vence
			}
		}
		return $out;
	}
}
