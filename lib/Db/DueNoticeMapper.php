<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\Exception;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_due_notices`.
 *
 * @template-extends QBMapper<DueNotice>
 */
class DueNoticeMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_due_notices', DueNotice::class);
	}

	/**
	 * Reserva o aviso (apontamento, tipo, prazo). A chave única decide a corrida entre duas execuções:
	 * só quem consegue gravar pode enviar.
	 *
	 * @return bool true se este aviso ainda não existia
	 */
	public function claim(string $topicGuid, string $kind, int $dueDate, int $now): bool {
		$n = new DueNotice();
		$n->setTopicGuid($topicGuid);
		$n->setKind($kind);
		$n->setDueDate($dueDate);
		$n->setNotifiedAt($now);
		try {
			$this->insert($n);
		} catch (Exception $e) {
			if ($e->getReason() === Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			throw $e;
		}
		return true;
	}

	/**
	 * Avisos já enviados dos apontamentos dados, como mapa `guid|tipo|prazo` → true.
	 *
	 * @param list<string> $guids
	 * @return array<string, true>
	 */
	public function sentKeys(array $guids): array {
		$out = [];
		foreach (array_chunk($guids, 500) as $chunk) {
			$qb = $this->db->getQueryBuilder();
			$qb->select('topic_guid', 'kind', 'due_date')->from($this->getTableName())
				->where($qb->expr()->in('topic_guid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)));
			$r = $qb->executeQuery();
			while ($row = $r->fetch()) {
				$out[self::key((string)$row['topic_guid'], (string)$row['kind'], (int)$row['due_date'])] = true;
			}
			$r->closeCursor();
		}
		return $out;
	}

	public static function key(string $topicGuid, string $kind, int $dueDate): string {
		return $topicGuid . '|' . $kind . '|' . $dueDate;
	}

	/** Apaga avisos antigos (o prazo já passou há muito e o apontamento deixou de importar). */
	public function purgeOlderThan(int $timestamp): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->lt('notified_at', $qb->createNamedParameter($timestamp, IQueryBuilder::PARAM_INT)));
		return $qb->executeStatement();
	}

	/** Apaga os avisos de um apontamento excluído. */
	public function deleteByTopic(string $topicGuid): int {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('topic_guid', $qb->createNamedParameter($topicGuid)));
		return $qb->executeStatement();
	}
}
