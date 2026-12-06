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
 * Etapa 5.1: metadados dos contêineres de informação.
 *
 * - `bimcde_containers`: um registro por contêiner (ID padronizado), com o estado e os números de revisão
 *   **neutros de idioma** (nenhuma letra ou rótulo é gravado);
 * - `bimcde_container_revisions`: histórico **somente de inserção** de cada decisão (quem, quando, hash);
 * - `bimcde_suitability_codes`: códigos de adequação próprios da obra, além dos padrão (que vivem no código
 *   e são traduzidos na exibição).
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000500Date20261214000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;

		if (!$schema->hasTable('bimcde_containers')) {
			$t = $schema->createTable('bimcde_containers');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('team_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('container_id', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('fileid_wip', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('fileid_shared', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('fileid_published', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'wip']);
			$t->addColumn('shared_rev', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('published_rev', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('wip_version', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('archived_rev', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('suitability_code', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('classification_code', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('title', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('updated_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('updated_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addUniqueIndex(['project_id', 'container_id'], 'bimcde_ct_key');
			$t->addIndex(['project_id', 'team_id'], 'bimcde_ct_team');
			$t->addIndex(['fileid_wip'], 'bimcde_ct_wip');
			$changed = true;
		}

		if (!$schema->hasTable('bimcde_container_revisions')) {
			$t = $schema->createTable('bimcde_container_revisions');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('container_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('rev_number', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('version_number', Types::INTEGER, ['notnull' => true, 'default' => 0]);
			$t->addColumn('fileid', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('nc_version_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('size', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('actor_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('decided_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('decision', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('comment', Types::TEXT, ['notnull' => false]);
			$t->addColumn('checklist_result', Types::JSON, ['notnull' => false]);
			$t->addIndex(['container_id', 'decided_at'], 'bimcde_cr_ct');
			$changed = true;
		}

		if (!$schema->hasTable('bimcde_suitability_codes')) {
			$t = $schema->createTable('bimcde_suitability_codes');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('state', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('label_pt', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addColumn('label_en', Types::STRING, ['notnull' => false, 'length' => 128]);
			$t->addUniqueIndex(['project_id', 'code'], 'bimcde_sc_key');
			$changed = true;
		}

		return $changed ? $schema : null;
	}
}
