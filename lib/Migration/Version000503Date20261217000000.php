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
 * Etapa 5.3 (revisão N3): `touched_at` marca a última vez que o pedido avançou (base do job de
 * recuperação de pedidos presos) e `proposed` guarda os metadados propostos no envio (adequação,
 * título, descrição, classificação), que só passam para o contêiner quando a aprovação é gravada.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000503Date20261217000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('bimcde_reviews')) {
			return null;
		}
		$t = $schema->getTable('bimcde_reviews');
		$changed = false;
		if (!$t->hasColumn('touched_at')) {
			$t->addColumn('touched_at', Types::BIGINT, ['notnull' => false]);
			$changed = true;
		}
		if (!$t->hasColumn('proposed')) {
			$t->addColumn('proposed', Types::JSON, ['notnull' => false]);
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
