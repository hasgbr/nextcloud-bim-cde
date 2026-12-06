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
 * Fechamento da fase 3: índice por `related_guid` em `bimcde_related_topics`. A busca "em qualquer
 * direção" (feita em todo GET de apontamento) filtra por `topic_guid` **ou** `related_guid`, e só o par
 * `(topic_guid, related_guid)` estava indexado.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000300Date20261212000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		if (!$schema->hasTable('bimcde_related_topics')) {
			return null;
		}
		$t = $schema->getTable('bimcde_related_topics');
		if ($t->hasIndex('bimcde_rel_related')) {
			return null;
		}
		$t->addIndex(['related_guid'], 'bimcde_rel_related');
		return $schema;
	}
}
