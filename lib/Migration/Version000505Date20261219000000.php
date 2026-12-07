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
 * Etapa 5.8: plano de entregas (ISO 19650-2 §5.4: TIDP por equipe, MIDP consolidado). Cada linha é um
 * entregável **previsto**: o ID do contêiner que a equipe vai entregar, o marco, a data prevista, o
 * responsável e o estado que a entrega alcança (compartilhado ou publicado).
 *
 * Não há coluna "entregue": o estado de entrega é calculado a partir do contêiner real (mesmo ID na obra), o que
 * vale para qualquer caminho de aprovação ou aceitação e não precisa de gancho em cada transição.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000505Date20261219000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('bimcde_deliverables')) {
			return null;
		}
		$t = $schema->createTable('bimcde_deliverables');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->setPrimaryKey(['id']);
		$t->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('team_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		// ID previsto do contêiner (o nome do arquivo sem extensão, conforme a convenção da obra)
		$t->addColumn('container_code', Types::STRING, ['notnull' => true, 'length' => 255]);
		$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
		$t->addColumn('milestone', Types::STRING, ['notnull' => false, 'length' => 120]);
		// aaaa-mm-dd: uma data de calendário, sem fuso
		$t->addColumn('due_date', Types::STRING, ['notnull' => false, 'length' => 10]);
		$t->addColumn('responsible', Types::STRING, ['notnull' => false, 'length' => 64]);
		// shared | published
		$t->addColumn('target_state', Types::STRING, ['notnull' => true, 'length' => 16]);
		$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('updated_by', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
		$t->addUniqueIndex(['project_id', 'container_code', 'target_state'], 'bimcde_dl_code');
		$t->addIndex(['project_id', 'team_id'], 'bimcde_dl_team');
		return $schema;
	}
}
