<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Migration;

use Closure;
use OCA\BimCde\Audit\AuditHasher;
use OCP\DB\ISchemaWrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\DB\Types;
use OCP\IDBConnection;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Etapa 5.10: trilha de auditoria com hash encadeado (ISO-16, R-02). Uma cadeia por obra (`chain_id` = id da
 * obra; 0 para os registros sem obra). Cada registro ganha `seq` (1, 2, 3… dentro da cadeia), `prev_hash` e
 * `entry_hash`; a tabela `bimcde_audit_head` guarda a ponta de cada cadeia e serve de trava (`SELECT … FOR UPDATE`)
 * para que dois registros simultâneos da mesma obra não bifurquem a cadeia.
 *
 * Os registros que já existem são selados aqui, em ordem de `id` (`postSchemaChange`): a história anterior a esta
 * versão só fica protegida **a partir do momento da atualização**, porque não havia selo antes. O índice único de
 * (`chain_id`, `seq`) vem na migration seguinte, depois do preenchimento.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000510Date20261220000000 extends SimpleMigrationStep {
	private const BATCH = 500;

	public function __construct(
		private readonly IDBConnection $db,
		private readonly AuditHasher $hasher,
	) {
	}

	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		$t = $schema->getTable('bimcde_audit');
		if (!$t->hasColumn('chain_id')) {
			$t->addColumn('chain_id', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$t->addColumn('seq', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('prev_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('entry_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addIndex(['project_id', 'actor_uid'], 'bimcde_aud_proj_actor');
			$changed = true;
		}
		if (!$schema->hasTable('bimcde_audit_head')) {
			$h = $schema->createTable('bimcde_audit_head');
			$h->addColumn('chain_id', Types::BIGINT, ['notnull' => true]);
			$h->addColumn('seq', Types::BIGINT, ['notnull' => true, 'default' => 0]);
			$h->addColumn('entry_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
			$h->setPrimaryKey(['chain_id']);
			$changed = true;
		}
		return $changed ? $schema : null;
	}

	/** Sela os registros existentes, cadeia por cadeia. Pode rodar de novo: só toca nos que ainda não têm selo. */
	#[\Override]
	public function postSchemaChange(IOutput $output, Closure $schemaClosure, array $options): void {
		$chains = [];
		$q = $this->db->getQueryBuilder();
		$q->selectDistinct('project_id')->from('bimcde_audit')->where($q->expr()->isNull('entry_hash'));
		$res = $q->executeQuery();
		while (($row = $res->fetch()) !== false) {
			$chains[] = $row['project_id'] === null ? 0 : (int)$row['project_id'];
		}
		$res->closeCursor();
		$total = 0;
		foreach ($chains as $chain) {
			$total += $this->sealChain($chain);
		}
		if ($total > 0) {
			$output->info("Trilha de auditoria: $total registros existentes selados em " . count($chains) . ' cadeia(s).');
		}
	}

	/**
	 * Sela os registros sem selo de uma cadeia, em lotes. Cada lote é uma transação que trava a ponta da cadeia
	 * (a mesma trava de `AuditService::log()`), sela, e move a ponta junto: uma queda no meio deixa a cadeia
	 * consistente (a nova execução recomeça da ponta) e gravações novas durante a atualização, feitas pelo código
	 * novo, entram na fila da trava em vez de repetir números de ordem.
	 */
	private function sealChain(int $chain): int {
		$sealed = 0;
		while (true) {
			$this->db->beginTransaction();
			try {
				$n = $this->sealBatch($chain);
				$this->db->commit();
			} catch (\Throwable $e) {
				$this->db->rollBack();
				throw $e;
			}
			$sealed += $n;
			if ($n < self::BATCH) {
				return $sealed;
			}
		}
	}

	/** Sela até BATCH registros sem selo da cadeia, dentro da transação em curso. Devolve quantos selou. */
	private function sealBatch(int $chain): int {
		$this->db->insertIgnoreConflict('bimcde_audit_head', ['chain_id' => $chain, 'seq' => 0, 'entry_hash' => null]);
		$q = $this->db->getQueryBuilder();
		$q->select('seq', 'entry_hash')->from('bimcde_audit_head')
			->where($q->expr()->eq('chain_id', $q->createNamedParameter($chain, IQueryBuilder::PARAM_INT)))
			->forUpdate();
		$res = $q->executeQuery();
		$h = $res->fetch();
		$res->closeCursor();
		$seq = $h === false ? 0 : (int)$h['seq'];
		$prev = $h === false || $h['entry_hash'] === null ? null : (string)$h['entry_hash'];

		$q = $this->db->getQueryBuilder();
		$q->select('*')->from('bimcde_audit')
			->where($q->expr()->isNull('entry_hash'))
			->andWhere($chain === 0 ? $q->expr()->isNull('project_id') : $q->expr()->eq('project_id', $q->createNamedParameter($chain, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC')->setMaxResults(self::BATCH);
		$res = $q->executeQuery();
		$rows = $res->fetchAll();
		$res->closeCursor();
		foreach ($rows as $r) {
			$seq++;
			$data = $r['data'] === null ? null : json_decode((string)$r['data'], true);
			$hash = $this->hasher->seal(
				$prev, $chain, $seq,
				$r['project_id'] === null ? null : (int)$r['project_id'],
				$r['actor_uid'], (string)$r['action'], $r['object_type'], $r['object_id'],
				is_array($data) ? $data : null, (int)$r['created_at'],
			);
			$u = $this->db->getQueryBuilder();
			$u->update('bimcde_audit')
				->set('chain_id', $u->createNamedParameter($chain, IQueryBuilder::PARAM_INT))
				->set('seq', $u->createNamedParameter($seq, IQueryBuilder::PARAM_INT))
				->set('prev_hash', $u->createNamedParameter($prev))
				->set('entry_hash', $u->createNamedParameter($hash))
				->where($u->expr()->eq('id', $u->createNamedParameter((int)$r['id'], IQueryBuilder::PARAM_INT)))
				->executeStatement();
			$prev = $hash;
		}
		if ($rows !== []) {
			$u = $this->db->getQueryBuilder();
			$u->update('bimcde_audit_head')
				->set('seq', $u->createNamedParameter($seq, IQueryBuilder::PARAM_INT))
				->set('entry_hash', $u->createNamedParameter($prev))
				->where($u->expr()->eq('chain_id', $u->createNamedParameter($chain, IQueryBuilder::PARAM_INT)))
				->executeStatement();
		}
		return count($rows);
	}
}
