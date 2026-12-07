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
 * Acesso à tabela `bimcde_reviews`.
 *
 * @template-extends QBMapper<Review>
 */
class ReviewMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_reviews', Review::class);
	}

	/** @throws DoesNotExistException */
	public function find(int $id): Review {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Pedidos da obra, do mais recente para o mais antigo.
	 *
	 * @param list<string>|null $statuses só estes estados; nulo = todos
	 * @param list<int>|null $teamIds só destas equipes; nulo = todas
	 * @return list<Review>
	 */
	public function findByProject(int $projectId, ?array $statuses = null, ?array $teamIds = null, int $limit = 200): array {
		if ($teamIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($statuses !== null) {
			$qb->andWhere($qb->expr()->in('status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		if ($teamIds !== null) {
			$qb->andWhere($qb->expr()->in('team_id', $qb->createNamedParameter($teamIds, IQueryBuilder::PARAM_INT_ARRAY)));
		}
		return $this->findEntities($qb);
	}

	/** O pedido em aberto do contêiner, se houver. */
	public function findOpenByContainer(int $containerId): ?Review {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('container_id', $qb->createNamedParameter($containerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('open_slot', $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Troca o estado **de forma atômica**: só vale se o pedido ainda está em um dos estados de origem. É
	 * isto que decide a corrida entre duas decisões simultâneas: uma vence, a outra recebe 0.
	 *
	 * @param list<string> $from estados de origem aceitos
	 * @param bool $release libera o lugar do contêiner na mesma instrução (decisão final)
	 * @return bool true se esta chamada fez a troca
	 */
	public function claim(int $id, array $from, string $to, bool $release = false): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('error', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
		if ($release) {
			$qb->set('open_slot', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
		}
		return $qb->executeStatement() === 1;
	}

	/**
	 * Reserva a execução de um pedido (troca otimista): só uma das execuções simultâneas (serviço, job,
	 * job de recuperação) que leram o mesmo `touched_at` consegue seguir.
	 *
	 * @param ?int $seen o `touched_at` que quem chama leu
	 * @return bool true se esta chamada ficou com a execução
	 */
	public function lease(int $id, string $status, ?int $seen): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$qb->andWhere($seen === null
			? $qb->expr()->isNull('touched_at')
			: $qb->expr()->eq('touched_at', $qb->createNamedParameter($seen, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Registra uma falha só se o pedido ainda está num dos estados esperados (não desfaz uma decisão
	 * que outra execução já gravou).
	 *
	 * @param list<string> $from
	 * @param bool $release libera o lugar do contêiner (falha definitiva)
	 */
	public function markFailed(int $id, array $from, string $to, string $error, bool $release, ?int $decidedAt): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('error', $qb->createNamedParameter($error))
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
		if ($release) {
			$qb->set('open_slot', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL));
			$qb->set('decided_at', $qb->createNamedParameter($decidedAt, IQueryBuilder::PARAM_INT));
		}
		return $qb->executeStatement() === 1;
	}

	/**
	 * Pedidos presos: em um dos estados dados e sem avançar desde `$before` (microssegundos), ou sem
	 * marca de tempo alguma.
	 *
	 * @param list<string> $statuses
	 * @return list<Review>
	 */
	public function findStuck(array $statuses, int $before, int $limit = 20): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('touched_at'),
				$qb->expr()->lt('touched_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)),
			))
			->orderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** Relógio do `touched_at`, em microssegundos. */
	public static function now(): int {
		return (int)(microtime(true) * 1_000_000);
	}
}
