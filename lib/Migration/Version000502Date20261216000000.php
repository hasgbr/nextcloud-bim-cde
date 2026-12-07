<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Etapa 5.3: pedidos de revisão (decisão A). Cada envio para revisão congela o arquivo em `_STAGING` e
 * vira uma linha aqui, que acompanha o pedido até a decisão. É a única tabela do fluxo que muda de
 * estado; o histórico imutável de decisões fica em `bimcde_container_revisions`.
 *
 * `open_slot` vale 1 enquanto o pedido está em andamento e NULL depois: a chave única
 * (`container_id`, `open_slot`) garante, sem depender de lógica da aplicação, no máximo um pedido em
 * aberto por contêiner (vários NULL não colidem em nenhum dos bancos suportados).
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000502Date20261216000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('bimcde_reviews')) {
			return null;
		}
		$t = $schema->createTable('bimcde_reviews');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->setPrimaryKey(['id']);
		$t->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('container_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('team_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		// freezing | pending | approving | approved | rejected | cancelled | failed
		$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
		$t->addColumn('open_slot', Types::SMALLINT, ['notnull' => false]);
		$t->addColumn('ext', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
		$t->addColumn('source_fileid', Types::BIGINT, ['notnull' => false]);
		$t->addColumn('target_rev', Types::INTEGER, ['notnull' => true, 'default' => 1]);
		$t->addColumn('sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
		$t->addColumn('size', Types::BIGINT, ['notnull' => false]);
		$t->addColumn('submitted_by', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('submitted_at', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('decided_by', Types::STRING, ['notnull' => false, 'length' => 64]);
		$t->addColumn('decided_at', Types::BIGINT, ['notnull' => false]);
		$t->addColumn('comment', Types::TEXT, ['notnull' => false]);
		$t->addColumn('checklist_result', Types::JSON, ['notnull' => false]);
		$t->addColumn('error', Types::TEXT, ['notnull' => false]);
		$t->addIndex(['project_id', 'status'], 'bimcde_rv_proj');
		$t->addIndex(['team_id', 'status'], 'bimcde_rv_team');
		$t->addUniqueIndex(['container_id', 'open_slot'], 'bimcde_rv_open');
		return $schema;
	}
}
