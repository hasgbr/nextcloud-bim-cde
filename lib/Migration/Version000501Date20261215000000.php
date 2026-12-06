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
 * Etapa 5.2: tabela de classificação da obra (`bimcde_classifications`), importada de um CSV fornecido
 * por quem administra a obra (ex.: a tabela da NBR 15965). O conteúdo é da obra; o app não traz tabela.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000501Date20261215000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if ($schema->hasTable('bimcde_classifications')) {
			return null;
		}
		$t = $schema->createTable('bimcde_classifications');
		$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$t->setPrimaryKey(['id']);
		$t->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
		$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 64]);
		$t->addColumn('description', Types::STRING, ['notnull' => true, 'length' => 255]);
		$t->addUniqueIndex(['project_id', 'code'], 'bimcde_cl_key');
		return $schema;
	}
}
