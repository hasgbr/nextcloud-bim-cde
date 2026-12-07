<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Etapa 5.10 (parte 2): índice único de (`chain_id`, `seq`) na auditoria, criado **depois** de a migration anterior
 * selar os registros existentes (com `seq` ainda nulo, o índice único falharia em bancos que não tratam NULL como
 * distinto). É a segunda defesa contra uma cadeia bifurcada; a primeira é a trava `FOR UPDATE` na ponta da cadeia.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000510Date20261220000100 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$t = $schema->getTable('bimcde_audit');
		if ($t->hasIndex('bimcde_aud_chain_seq')) {
			return null;
		}
		$t->addUniqueIndex(['chain_id', 'seq'], 'bimcde_aud_chain_seq');
		return $schema;
	}
}
