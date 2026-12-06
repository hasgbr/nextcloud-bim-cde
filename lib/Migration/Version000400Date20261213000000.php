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
 * Etapa 4.4: registro dos avisos de prazo já enviados (`bimcde_due_notices`). A chave
 * (apontamento, tipo, data do prazo) garante que o job diário avise uma vez só por prazo e que, ao
 * mudar o prazo, o aviso volte a valer.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000400Date20261213000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('bimcde_due_notices')) {
			return null;
		}
		$t = $schema->createTable('bimcde_due_notices');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->setPrimaryKey(['id']);
		$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
		$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
		$t->addColumn('due_date', Types::BIGINT, ['notnull' => true]);
		$t->addColumn('notified_at', Types::BIGINT, ['notnull' => true]);
		$t->addUniqueIndex(['topic_guid', 'kind', 'due_date'], 'bimcde_dn_key');
		$t->addIndex(['notified_at'], 'bimcde_dn_when');
		return $schema;
	}
}
