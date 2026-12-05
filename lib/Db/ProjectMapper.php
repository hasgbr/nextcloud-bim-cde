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
 * Acesso à tabela `bimcde_projects`.
 *
 * @template-extends QBMapper<Project>
 */
class ProjectMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_projects', Project::class);
	}

	/**
	 * @throws DoesNotExistException se a obra não existe
	 * @throws MultipleObjectsReturnedException nunca, em tese (chave primária)
	 */
	public function find(int $id): Project {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Obra pelo código (único, ex.: `OBR1`).
	 *
	 * @throws DoesNotExistException se não existe
	 * @throws MultipleObjectsReturnedException nunca, em tese (índice único)
	 */
	public function findByCode(string $code): Project {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('code', $qb->createNamedParameter($code)));
		return $this->findEntity($qb);
	}

	/** Se alguma obra tem esta conta como dona dos arquivos (sem diferenciar maiúsculas). */
	public function existsWithOwner(string $uid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('id')->from($this->getTableName())
			->where($qb->expr()->eq($qb->func()->lower('owner_uid'), $qb->createNamedParameter(strtolower($uid))))
			->setMaxResults(1);
		$result = $qb->executeQuery();
		$found = $result->fetchOne() !== false;
		$result->closeCursor();
		return $found;
	}

	/** @return list<Project> todas as obras, ordenadas pelo código */
	public function findAll(): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())->orderBy('code', 'ASC');
		return $this->findEntities($qb);
	}

	/** @return list<Project> obras de um modo (`iso` ou `legacy`), ordenadas pelo código */
	public function findByMode(string $mode): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('mode', $qb->createNamedParameter($mode)))
			->orderBy('code', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * @param list<int> $ids
	 * @return list<Project> as obras com esses ids (ignora ids inexistentes), ordenadas pelo código
	 */
	public function findByIds(array $ids): array {
		if ($ids === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('id', $qb->createNamedParameter($ids, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('code', 'ASC');
		return $this->findEntities($qb);
	}
}
