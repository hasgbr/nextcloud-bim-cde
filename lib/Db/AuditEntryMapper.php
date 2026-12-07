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

	/**
	 * Trava a ponta da cadeia (`SELECT … FOR UPDATE`, criando a linha na primeira vez) e devolve onde ela está. A trava vale até o fim
	 * da transação em curso: quem registra a seguir na mesma cadeia espera, e depois lê a ponta já atualizada.
	 *
	 * @return array{seq: int, hash: ?string}
	 */
	public function lockHead(int $chainId): array {
		$this->db->insertIgnoreConflict('bimcde_audit_head', ['chain_id' => $chainId, 'seq' => 0, 'entry_hash' => null]);
		$qb = $this->db->getQueryBuilder();
		$qb->select('seq', 'entry_hash')->from('bimcde_audit_head')
			->where($qb->expr()->eq('chain_id', $qb->createNamedParameter($chainId, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		if ($row === false) {
			throw new LogicException('Ponta da cadeia de auditoria não encontrada');
		}
		return ['seq' => (int)$row['seq'], 'hash' => $row['entry_hash'] === null ? null : (string)$row['entry_hash']];
	}

	/** Avança a ponta da cadeia (na mesma transação que gravou o registro). */
	public function moveHead(int $chainId, int $seq, string $hash): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update('bimcde_audit_head')
			->set('seq', $qb->createNamedParameter($seq, IQueryBuilder::PARAM_INT))
			->set('entry_hash', $qb->createNamedParameter($hash))
			->where($qb->expr()->eq('chain_id', $qb->createNamedParameter($chainId, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}

	/**
	 * A ponta registrada de uma cadeia, sem travar; null se a cadeia nunca teve registro.
	 *
	 * @return array{seq: int, hash: ?string}|null
	 */
	public function head(int $chainId): ?array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('seq', 'entry_hash')->from('bimcde_audit_head')
			->where($qb->expr()->eq('chain_id', $qb->createNamedParameter($chainId, IQueryBuilder::PARAM_INT)));
		$res = $qb->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return $row === false ? null : ['seq' => (int)$row['seq'], 'hash' => $row['entry_hash'] === null ? null : (string)$row['entry_hash']];
	}

	/**
	 * Os ids de todas as cadeias conhecidas (pelas pontas e pelos registros), ou só a da obra pedida.
	 *
	 * @return list<int>
	 */
	public function chainIds(?int $projectId = null): array {
		if ($projectId !== null) {
			return [$projectId];
		}
		$ids = [];
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('chain_id')->from('bimcde_audit_head');
		$res = $qb->executeQuery();
		while (($row = $res->fetch()) !== false) {
			$ids[(int)$row['chain_id']] = true;
		}
		$res->closeCursor();
		$qb = $this->db->getQueryBuilder();
		$qb->selectDistinct('chain_id')->from('bimcde_audit');
		$res = $qb->executeQuery();
		while (($row = $res->fetch()) !== false) {
			$ids[(int)$row['chain_id']] = true;
		}
		$res->closeCursor();
		$out = array_keys($ids);
		sort($out);
		return $out;
	}

	/**
	 * Registros selados de uma cadeia com `seq` maior que `$afterSeq`, em ordem.
	 *
	 * @return list<AuditEntry>
	 */
	public function chainBatch(int $chainId, int $afterSeq, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('chain_id', $qb->createNamedParameter($chainId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->gt('seq', $qb->createNamedParameter($afterSeq, IQueryBuilder::PARAM_INT)))
			->orderBy('seq', 'ASC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** Quantos registros ainda não têm selo (inseridos por fora do serviço). Com `$projectId`, só os da obra. */
	public function countUnsealed(?int $projectId = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
			->where($qb->expr()->orX($qb->expr()->isNull('entry_hash'), $qb->expr()->isNull('seq')));
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)));
		}
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}

	/**
	 * Registros com selo mas fora de qualquer cadeia conferível: `seq` menor que 1 ou `chain_id` diferente da obra do registro.
	 * O conferidor só percorre `chain_id = X` e `seq >= 1`; sem esta contagem, uma linha plantada fora desse
	 * filtro apareceria na lista e nos relatórios sem nunca ser verificada. Com `$projectId`, só os da obra
	 * (por `project_id` ou por `chain_id`).
	 */
	public function countStrays(?int $projectId = null): int {
		$qb = $this->db->getQueryBuilder();
		$qb->select($qb->func()->count('*', 'n'))->from($this->getTableName())
			->where($qb->expr()->isNotNull('seq'))
			->andWhere($qb->expr()->orX(
				$qb->expr()->lt('seq', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)),
				$qb->expr()->andX($qb->expr()->isNotNull('project_id'), $qb->expr()->neq('chain_id', 'project_id')),
				$qb->expr()->andX($qb->expr()->isNull('project_id'), $qb->expr()->neq('chain_id', $qb->createNamedParameter(0, IQueryBuilder::PARAM_INT))),
			));
		if ($projectId !== null) {
			$qb->andWhere($qb->expr()->orX(
				$qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)),
				$qb->expr()->eq('chain_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)),
			));
		}
		$res = $qb->executeQuery();
		$n = (int)$res->fetchOne();
		$res->closeCursor();
		return $n;
	}

	/**
	 * Os registros mais recentes de um autor na obra, do mais novo para o mais antigo.
	 *
	 * @return list<AuditEntry>
	 */
	public function findByActor(int $projectId, string $actorUid, int $limit): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('actor_uid', $qb->createNamedParameter($actorUid)))
			->orderBy('id', 'DESC')->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/**
	 * Os registros de um objeto na obra (por exemplo, o histórico de uma participação).
	 *
	 * @return list<AuditEntry>
	 */
	public function findByObject(int $projectId, string $objectType, string $objectId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('object_type', $qb->createNamedParameter($objectType)))
			->andWhere($qb->expr()->eq('object_id', $qb->createNamedParameter($objectId)))
			->orderBy('id', 'DESC')->setMaxResults(200);
		return array_reverse($this->findEntities($qb));
	}
}
