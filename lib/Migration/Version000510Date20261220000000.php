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

	private function sealChain(int $chain): int {
		$head = $this->head($chain);
		$seq = $head['seq'];
		$prev = $head['hash'];
		$sealed = 0;
		$after = 0;
		while (true) {
			$q = $this->db->getQueryBuilder();
			$q->select('*')->from('bimcde_audit')
				->where($q->expr()->isNull('entry_hash'))
				->andWhere($q->expr()->gt('id', $q->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
				->andWhere($chain === 0 ? $q->expr()->isNull('project_id') : $q->expr()->eq('project_id', $q->createNamedParameter($chain, IQueryBuilder::PARAM_INT)))
				->orderBy('id', 'ASC')->setMaxResults(self::BATCH);
			$res = $q->executeQuery();
			$rows = $res->fetchAll();
			$res->closeCursor();
			if ($rows === []) {
				break;
			}
			foreach ($rows as $r) {
				$after = (int)$r['id'];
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
					->where($u->expr()->eq('id', $u->createNamedParameter($after, IQueryBuilder::PARAM_INT)))
					->executeStatement();
				$prev = $hash;
				$sealed++;
			}
		}
		$this->db->insertIgnoreConflict('bimcde_audit_head', ['chain_id' => $chain, 'seq' => 0, 'entry_hash' => null]);
		$u = $this->db->getQueryBuilder();
		$u->update('bimcde_audit_head')
			->set('seq', $u->createNamedParameter($seq, IQueryBuilder::PARAM_INT))
			->set('entry_hash', $u->createNamedParameter($prev))
			->where($u->expr()->eq('chain_id', $u->createNamedParameter($chain, IQueryBuilder::PARAM_INT)))
			->executeStatement();
		return $sealed;
	}

	/** @return array{seq: int, hash: ?string} ponta atual da cadeia (vazia: 0 e null) */
	private function head(int $chain): array {
		$q = $this->db->getQueryBuilder();
		$q->select('seq', 'entry_hash')->from('bimcde_audit_head')->where($q->expr()->eq('chain_id', $q->createNamedParameter($chain, IQueryBuilder::PARAM_INT)));
		$res = $q->executeQuery();
		$row = $res->fetch();
		$res->closeCursor();
		return $row === false ? ['seq' => 0, 'hash' => null] : ['seq' => (int)$row['seq'], 'hash' => $row['entry_hash'] === null ? null : (string)$row['entry_hash']];
	}
}
