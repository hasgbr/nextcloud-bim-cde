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
	 * Trava a linha do contêiner **se ele ainda é a revisão compartilhada esperada** (estado, número e
	 * arquivo). O UPDATE toma o bloqueio da linha até o fim da transação: quem aprova uma nova revisão ou
	 * devolve o contêiner ao WIP não consegue gravar enquanto o envio de um pacote o congela, e vice-versa.
	 * Num banco que não conta linhas sem mudança, a conferência por leitura cobre o caso.
	 */
	public function lockShared(int $id, int $rev, int $fileid, string $uid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('updated_by', $qb->createNamedParameter($uid))
			->set('updated_at', $qb->createNamedParameter(time(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter('shared')))
			->andWhere($qb->expr()->eq('shared_rev', $qb->createNamedParameter($rev, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('fileid_shared', $qb->createNamedParameter($fileid, IQueryBuilder::PARAM_INT)));
		if ($qb->executeStatement() === 1) {
			return true;
		}
		try {
			$c = $this->find($id);
		} catch (DoesNotExistException) {
			return false;
		}
		return $c->getState() === 'shared' && $c->getSharedRev() === $rev && $c->getFileidShared() === $fileid;
	}

	/**
	 * Troca o estado só se ainda é `$from` (troca atômica: de duas retiradas simultâneas só uma vence).
	 * Com `$sharedRev`/`$publishedRev`, exige também que as revisões ainda sejam as que quem chama leu
	 * antes de começar: uma operação longa (arquivar) que calculou o plano sobre a revisão N não pode
	 * registrar o resultado se, no meio da cópia, uma aprovação já levou o contêiner à revisão N+1.
	 */
	public function claimState(int $id, string $from, string $to, ?int $sharedRev = null, ?int $publishedRev = null): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('state', $qb->createNamedParameter($to))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('state', $qb->createNamedParameter($from)));
		if ($sharedRev !== null) {
			$qb->andWhere($qb->expr()->eq('shared_rev', $qb->createNamedParameter($sharedRev, IQueryBuilder::PARAM_INT)));
		}
		if ($publishedRev !== null) {
			$qb->andWhere($qb->expr()->eq('published_rev', $qb->createNamedParameter($publishedRev, IQueryBuilder::PARAM_INT)));
		}
		return $qb->executeStatement() === 1;
	}
}
