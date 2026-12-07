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
 * Acesso à tabela `bimcde_packages`.
 *
 * @template-extends QBMapper<Package>
 */
class PackageMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_packages', Package::class);
	}

	/** @throws DoesNotExistException */
	public function find(int $id): Package {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/**
	 * Pacotes da obra, do mais recente para o mais antigo.
	 *
	 * @param list<string>|null $statuses só estes estados; nulo = todos
	 * @return list<Package>
	 */
	public function findByProject(int $projectId, ?array $statuses = null, int $limit = 200): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'DESC')
			->setMaxResults($limit);
		if ($statuses !== null) {
			$qb->andWhere($qb->expr()->in('status', $qb->createNamedParameter($statuses, IQueryBuilder::PARAM_STR_ARRAY)));
		}
		return $this->findEntities($qb);
	}

	/**
	 * Troca o estado **de forma atômica**: só vale se o pacote ainda está em um dos estados de origem.
	 * Decide a corrida entre duas decisões simultâneas: uma vence, a outra recebe `false`.
	 *
	 * @param list<string> $from estados de origem aceitos
	 */
	public function claim(int $id, array $from, string $to): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('error', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Como `claim`, gravando na mesma instrução quem decidiu e o comentário: o pacote nunca fica em
	 * `accepting` sem o aceitante registrado.
	 *
	 * @param list<string> $from estados de origem aceitos
	 */
	public function claimDecision(int $id, array $from, string $to, string $uid, ?string $comment): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter($to))
			->set('error', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('decided_by', $qb->createNamedParameter($uid))
			->set('decision_comment', $comment === null ? $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL) : $qb->createNamedParameter($comment))
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->in('status', $qb->createNamedParameter($from, IQueryBuilder::PARAM_STR_ARRAY)));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Devolve um pacote em `accepting` a `authorized` quando a verificação prévia falhou (nada foi
	 * publicado): o erro fica anotado e a parte requerente pode aceitar de novo ou rejeitar.
	 */
	public function revertToAuthorized(int $id, string $error): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('status', $qb->createNamedParameter('authorized'))
			->set('error', $qb->createNamedParameter($error))
			->set('decided_by', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('decision_comment', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter('accepting')));
		return $qb->executeStatement() === 1;
	}

	/**
	 * Reserva a execução da aceitação (troca otimista sobre `touched_at`): só uma das execuções
	 * simultâneas que leram o mesmo valor segue. Devolve a nova marca (usada para renovar a reserva a
	 * cada etapa: quem a perdeu descobre na renovação) ou null se outra execução ficou com o pacote.
	 */
	public function lease(int $id, string $status, ?int $seen): ?int {
		$token = self::now();
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('touched_at', $qb->createNamedParameter($token, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$qb->andWhere($seen === null
			? $qb->expr()->isNull('touched_at')
			: $qb->expr()->eq('touched_at', $qb->createNamedParameter($seen, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement() === 1 ? $token : null;
	}

	/** Anota o erro da última tentativa sem mudar o estado (a aceitação continua e é retomada). */
	public function noteError(int $id, string $status, string $error): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('error', $qb->createNamedParameter($error))
			->set('touched_at', $qb->createNamedParameter(self::now(), IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
		$qb->executeStatement();
	}

	/**
	 * Pacotes em aceitação sem avançar desde `$before` (microssegundos) ou sem marca de tempo.
	 *
	 * @return list<Package>
	 */
	public function findStuck(string $status, int $before, int $limit = 20): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('status', $qb->createNamedParameter($status)))
			->andWhere($qb->expr()->orX(
				$qb->expr()->isNull('touched_at'),
				$qb->expr()->lt('touched_at', $qb->createNamedParameter($before, IQueryBuilder::PARAM_INT)),
			))
			// os mais antigos primeiro: um pacote que falha sempre (e anota o erro, atualizando a marca) vai para o
			// fim da fila e não impede os outros de serem retomados
			->orderBy('touched_at', 'ASC')
			->addOrderBy('id', 'ASC')
			->setMaxResults($limit);
		return $this->findEntities($qb);
	}

	/** Relógio do `touched_at`, em microssegundos. */
	public static function now(): int {
		return ReviewMapper::now();
	}
}
