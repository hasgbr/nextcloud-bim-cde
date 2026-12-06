<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\ITable;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/**
 * Etapa 3.1: tabelas dos apontamentos (modelo BCF 3.0). Mapeamento em `docs/bcf-model.md`.
 *
 * Mesmas convenções da primeira migration (prefixo `bimcde_`, nomes ≤ 27 caracteres, datas em
 * segundos Unix, sem chaves estrangeiras). Os filhos apontam para o apontamento pelo GUID (texto de
 * 36 caracteres), que é o identificador da BCF; o `id` numérico é só da tabela.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000200Date20261211000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('bimcde_topics')) {
			$t = $schema->createTable('bimcde_topics');
			self::id($t);
			$t->addColumn('guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('seq', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('server_assigned_id', Types::STRING, ['notnull' => true, 'length' => 48]);
			$t->addColumn('topic_type', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('topic_status', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('priority', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('index_no', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('labels', Types::JSON, ['notnull' => false]);
			$t->addColumn('creation_date', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('creation_author', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('modified_date', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('modified_author', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('assigned_to', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('stage', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('due_date', Types::BIGINT, ['notnull' => false]);
			$t->addUniqueIndex(['guid'], 'bimcde_top_guid');
			$t->addUniqueIndex(['project_id', 'seq'], 'bimcde_top_proj_seq');
			$t->addIndex(['project_id', 'topic_status'], 'bimcde_top_proj_stat');
			$t->addIndex(['assigned_to'], 'bimcde_top_assignee');
		}

		if (!$schema->hasTable('bimcde_topic_files')) {
			$t = $schema->createTable('bimcde_topic_files');
			self::id($t);
			$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('ifc_project', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('filename', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('date', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('reference', Types::STRING, ['notnull' => false, 'length' => 1024]);
			$t->addIndex(['topic_guid'], 'bimcde_tfile_topic');
		}

		if (!$schema->hasTable('bimcde_comments')) {
			$t = $schema->createTable('bimcde_comments');
			self::id($t);
			$t->addColumn('guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('date', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('author', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('comment', Types::TEXT, ['notnull' => true]);
			$t->addColumn('viewpoint_guid', Types::STRING, ['notnull' => false, 'length' => 36]);
			$t->addColumn('modified_date', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('modified_author', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addUniqueIndex(['guid'], 'bimcde_com_guid');
			$t->addIndex(['topic_guid'], 'bimcde_com_topic');
		}

		if (!$schema->hasTable('bimcde_viewpoints')) {
			$t = $schema->createTable('bimcde_viewpoints');
			self::id($t);
			$t->addColumn('guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('index_no', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('camera', Types::JSON, ['notnull' => false]);
			$t->addColumn('lines', Types::JSON, ['notnull' => false]);
			$t->addColumn('clipping_planes', Types::JSON, ['notnull' => false]);
			$t->addColumn('components', Types::JSON, ['notnull' => false]);
			$t->addColumn('pdf_markup', Types::JSON, ['notnull' => false]);
			$t->addColumn('snapshot_path', Types::STRING, ['notnull' => false, 'length' => 512]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addUniqueIndex(['guid'], 'bimcde_vp_guid');
			$t->addIndex(['topic_guid'], 'bimcde_vp_topic');
		}

		if (!$schema->hasTable('bimcde_doc_refs')) {
			$t = $schema->createTable('bimcde_doc_refs');
			self::id($t);
			$t->addColumn('guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('file_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('url', Types::STRING, ['notnull' => false, 'length' => 2000]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addIndex(['topic_guid'], 'bimcde_dref_topic');
		}

		if (!$schema->hasTable('bimcde_related_topics')) {
			$t = $schema->createTable('bimcde_related_topics');
			self::id($t);
			$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('related_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addUniqueIndex(['topic_guid', 'related_guid'], 'bimcde_rel_pair');
		}

		if (!$schema->hasTable('bimcde_proj_extensions')) {
			$t = $schema->createTable('bimcde_proj_extensions');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('data', Types::JSON, ['notnull' => true]);
			$t->addUniqueIndex(['project_id'], 'bimcde_pext_proj');
		}

		if (!$schema->hasTable('bimcde_topic_events')) {
			$t = $schema->createTable('bimcde_topic_events');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('topic_guid', Types::STRING, ['notnull' => true, 'length' => 36]);
			$t->addColumn('comment_guid', Types::STRING, ['notnull' => false, 'length' => 36]);
			$t->addColumn('date', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('author', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 48]);
			$t->addColumn('value', Types::JSON, ['notnull' => false]);
			$t->addIndex(['topic_guid', 'date'], 'bimcde_tev_topic');
			$t->addIndex(['project_id', 'date'], 'bimcde_tev_proj');
		}

		return $schema;
	}

	/** Chave primária BIGINT autoincremento `id`. */
	private static function id(ITable $table): void {
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id']);
	}
}
