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
 * Etapa 1.1: tabelas de obras, equipes, membros, shares gerenciados, regras da camada 2 e auditoria.
 *
 * Convenções (docs/architecture.md, "Banco de dados"):
 * - prefixo `bimcde_`, nomes ≤ 27 caracteres e colunas em snake_case;
 * - datas em segundos Unix (BIGINT), sem fuso;
 * - sem chaves estrangeiras (convenção do Nextcloud); a integridade fica com os serviços e com
 *   `occ bimcde:repair`;
 * - regras do Oracle: colunas NOT NULL sem default '' ou 0; textos longos em TEXT.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration (LESSONS §L-4).
 */
class Version000100Date20261210000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();

		if (!$schema->hasTable('bimcde_projects')) {
			$t = $schema->createTable('bimcde_projects');
			self::id($t);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 32]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('description', Types::TEXT, ['notnull' => false]);
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'active']);
			$t->addColumn('mode', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'iso']);
			$t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('root_fileid', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('root_path', Types::STRING, ['notnull' => false, 'length' => 4000]);
			$t->addColumn('wip_fileid', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('template', Types::JSON, ['notnull' => false]);
			$t->addColumn('settings', Types::JSON, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addUniqueIndex(['code'], 'bimcde_proj_code');
		}

		if (!$schema->hasTable('bimcde_teams')) {
			$t = $schema->createTable('bimcde_teams');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('code', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('organization', Types::STRING, ['notnull' => false, 'length' => 255]);
			$t->addColumn('discipline_code', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('wip_fileid', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('group_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addUniqueIndex(['project_id', 'code'], 'bimcde_team_proj_code');
		}

		if (!$schema->hasTable('bimcde_members')) {
			$t = $schema->createTable('bimcde_members');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('principal_type', Types::STRING, ['notnull' => true, 'length' => 8]);
			$t->addColumn('principal_id', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('team_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('added_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('added_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('ended_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('ended_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('end_reason', Types::TEXT, ['notnull' => false]);
			$t->addIndex(['project_id', 'principal_id'], 'bimcde_mem_proj_princ');
			$t->addIndex(['principal_type', 'principal_id'], 'bimcde_mem_princ');
			$t->addIndex(['team_id'], 'bimcde_mem_team');
		}

		if (!$schema->hasTable('bimcde_shares')) {
			$t = $schema->createTable('bimcde_shares');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('kind', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('team_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('nc_share_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('group_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('permissions', Types::INTEGER, ['notnull' => true]);
			$t->addIndex(['project_id'], 'bimcde_shr_proj');
			$t->addIndex(['nc_share_id'], 'bimcde_shr_ncshare');
		}

		if (!$schema->hasTable('bimcde_acl_rules')) {
			$t = $schema->createTable('bimcde_acl_rules');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('role', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('team_id', Types::BIGINT, ['notnull' => false]);
			// relativo à raiz da obra, sem barras nas pontas; raiz = NULL (o Oracle trata '' como NULL)
			$t->addColumn('path', Types::STRING, ['notnull' => false, 'length' => 4000]);
			$t->addColumn('permissions', Types::INTEGER, ['notnull' => true]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addIndex(['project_id'], 'bimcde_acl_proj');
		}

		if (!$schema->hasTable('bimcde_audit')) {
			$t = $schema->createTable('bimcde_audit');
			self::id($t);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('actor_uid', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('action', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('object_type', Types::STRING, ['notnull' => false, 'length' => 32]);
			$t->addColumn('object_id', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('data', Types::JSON, ['notnull' => false]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addIndex(['project_id', 'created_at'], 'bimcde_aud_proj_time');
		}

		return $schema;
	}

	/** Chave primária BIGINT autoincremento `id`. */
	private static function id(ITable $table): void {
		$table->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
		$table->setPrimaryKey(['id']);
	}
}
