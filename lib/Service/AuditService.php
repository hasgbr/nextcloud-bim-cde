<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Service;

use OCA\BimCde\Audit\AuditHasher;
use OCA\BimCde\Db\AuditEntry;
use OCA\BimCde\Db\AuditEntryMapper;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IDBConnection;
use Throwable;

/**
 * Grava a trilha de auditoria do app (somente inserção; ISO 19650-2 §5.1.7 e 19650-5).
 *
 * Guarda o uid do ator, nunca o nome exibido (LGPD, R-19): o nome é resolvido na exibição.
 * `actor` nulo = ação do sistema (job, occ sem usuário).
 *
 * Cada registro entra numa **cadeia por obra** (`chain_id` = id da obra; 0 sem obra) e é selado com HMAC (ver
 * `AuditHasher`): `seq` sequencial, `prev_hash` do anterior e `entry_hash` próprio (etapa 5.10). A ponta da cadeia
 * é travada com `SELECT … FOR UPDATE` até o fim da transação: dois registros simultâneos da mesma obra não pegam
 * o mesmo `seq`; o segundo espera (também quando quem chama já está dentro de uma transação) e lê a ponta nova.
 */
class AuditService {
	public function __construct(
		private readonly AuditEntryMapper $mapper,
		private readonly ITimeFactory $time,
		private readonly IDBConnection $db,
		private readonly AuditHasher $hasher,
	) {
	}

	/**
	 * @param string $action código estável em inglês, ex. `project.created`, `member.added`
	 * @param array<string, mixed> $data detalhes (sem dados sensíveis; JSON)
	 */
	public function log(?int $projectId, ?string $actor, string $action, ?string $objectType = null, ?string $objectId = null, array $data = []): AuditEntry {
		$e = new AuditEntry();
		$e->setProjectId($projectId);
		$e->setActorUid($actor);
		$e->setAction($action);
		$e->setObjectType($objectType);
		$e->setObjectId($objectId);
		$payload = $data === [] ? null : $data;
		$e->setData($payload);
		$e->setCreatedAt($this->time->getTime());
		$chain = $projectId ?? 0;
		$e->setChainId($chain);

		// Dentro de uma transação do chamador, a trava dura até ela terminar; fora de uma, abrimos a nossa.
		$own = !$this->db->inTransaction();
		if ($own) {
			$this->db->beginTransaction();
		}
		try {
			$head = $this->mapper->lockHead($chain);
			$seq = $head['seq'] + 1;
			$hash = $this->hasher->seal($head['hash'], $chain, $seq, $projectId, $actor, $action, $objectType, $objectId, $payload, $e->getCreatedAt());
			$e->setSeq($seq);
			$e->setPrevHash($head['hash']);
			$e->setEntryHash($hash);
			$e = $this->mapper->insert($e);
			$this->mapper->moveHead($chain, $seq, $hash);
			if ($own) {
				$this->db->commit();
			}
		} catch (Throwable $t) {
			if ($own) {
				$this->db->rollBack();
			}
			throw $t;
		}
		return $e;
	}
}
