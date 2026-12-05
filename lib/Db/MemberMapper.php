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
 * Acesso à tabela `bimcde_members`.
 *
 * @template-extends QBMapper<Member>
 */
class MemberMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_members', Member::class);
	}

	/**
	 * @throws DoesNotExistException se não existe
	 * @throws MultipleObjectsReturnedException nunca, em tese (chave primária)
	 */
	public function find(int $id): Member {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return list<Member> registros da obra, por id */
	public function findByProject(int $projectId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Remove todos os registros da obra (usado na compensação de uma criação que falhou e no repair).
	 *
	 * @return int quantidade removida
	 */
	public function deleteByProject(int $projectId): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** @return list<Member> participações ativas (sem `ended_at`) da obra */
	public function findActiveByProject(int $projectId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('ended_at'))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Participações ativas de um usuário: diretas e pelos grupos dele, em todas as obras ou numa só.
	 *
	 * @param list<string> $groupIds grupos do usuário (IGroupManager::getUserGroupIds)
	 * @return list<Member>
	 */
	public function findActiveForUser(string $uid, array $groupIds, ?int $projectId = null): array {
		$qb = $this->db->getQueryBuilder();
		$principal = $qb->expr()->andX(
			$qb->expr()->eq('principal_type', $qb->createNamedParameter(Member::PRINCIPAL_USER)),
			$qb->expr()->eq('principal_id', $qb->createNamedParameter($uid)),
		);
		if ($groupIds !== []) {
			$principal = $qb->expr()->orX($principal, $qb->expr()->andX(
				$qb->expr()->eq('principal_type', $qb->createNamedParameter(Member::PRINCIPAL_GROUP)),
				$qb->expr()->in('principal_id', $qb->createNamedParameter($groupIds, IQueryBuilder::PARAM_STR_ARRAY)),
			));
		}
		$qb->select('*')->from($this->getTableName())
			->where($principal)
			->andWhere($qb->expr()->isNull('ended_at'))
			->orderBy('id', 'ASC');
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Participações ativas de um principal (usuário ou grupo do Nextcloud) em todas as obras.
	 * Usado para sincronizar grupos quando a composição de um grupo-principal muda.
	 *
	 * @return list<Member>
	 */
	public function findActiveByPrincipal(string $principalType, string $principalId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('principal_type', $qb->createNamedParameter($principalType)))
			->andWhere($qb->expr()->eq('principal_id', $qb->createNamedParameter($principalId)))
			->andWhere($qb->expr()->isNull('ended_at'))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}
}
