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
 * Acesso à tabela `bimcde_containers`.
 *
 * @template-extends QBMapper<Container>
 */
class ContainerMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_containers', Container::class);
	}

	/** @throws DoesNotExistException */
	public function find(int $id): Container {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @throws DoesNotExistException */
	public function findByContainerId(int $projectId, string $containerId): Container {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('container_id', $qb->createNamedParameter($containerId)));
		return $this->findEntity($qb);
	}

	/** @return list<Container> contêineres da obra, pelo ID padronizado */
	public function findByProject(int $projectId, ?int $teamId = null): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('container_id', 'ASC');
		if ($teamId !== null) {
			$qb->andWhere($qb->expr()->eq('team_id', $qb->createNamedParameter($teamId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Troca o estado só se ainda é `$from` (troca atômica: de duas retiradas simultâneas só uma vence).
	 */
	public function claimState(int $id, string $from, string $to): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter($to))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($from)));
		return $qb->executeStatement() === 1;
	}
}
