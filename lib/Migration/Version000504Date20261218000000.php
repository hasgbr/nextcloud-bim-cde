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
 * Etapa 5.5 (decisão B): pacotes de entrega. Um pacote reúne as revisões compartilhadas de vários
 * contêineres e é decidido **inteiro** (ISO 19650-2 §5.7): autorização pela parte fornecedora líder,
 * aceitação pela parte requerente. A aceitação copia cada item para a área Publicado.
 *
 * `bimcde_pkg_items.open_container` guarda o id do contêiner enquanto o pacote do item está em andamento (a
 * partir do envio) e NULL depois: a chave única garante que um contêiner está em no máximo um pacote em
 * andamento, sem depender de lógica da aplicação.
 *
 * IMUTÁVEL depois de mergeada: mudanças de schema exigem uma nova migration.
 */
class Version000504Date20261218000000 extends SimpleMigrationStep {
	/**
	 * @param Closure(): ISchemaWrapper $schemaClosure
	 */
	#[\Override]
	public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper {
		/** @var ISchemaWrapper $schema */
		$schema = $schemaClosure();
		$changed = false;
		if (!$schema->hasTable('bimcde_packages')) {
			$t = $schema->createTable('bimcde_packages');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('project_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
			$t->addColumn('milestone', Types::STRING, ['notnull' => false, 'length' => 120]);
			// draft | submitted | authorized | accepting | accepted | rejected
			$t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16]);
			$t->addColumn('created_by', Types::STRING, ['notnull' => true, 'length' => 64]);
			$t->addColumn('created_at', Types::BIGINT, ['notnull' => true]);
			$t->addColumn('submitted_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('submitted_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('authorized_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('authorized_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('authorize_comment', Types::TEXT, ['notnull' => false]);
			// quem encerrou o pacote (aceitou ou rejeitou) e quando
			$t->addColumn('decided_by', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('decided_at', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('decision_comment', Types::TEXT, ['notnull' => false]);
			// em que fase a rejeição aconteceu: submitted (pela parte líder) ou authorized (pela requerente)
			$t->addColumn('reject_stage', Types::STRING, ['notnull' => false, 'length' => 16]);
			$t->addColumn('error', Types::TEXT, ['notnull' => false]);
			$t->addColumn('touched_at', Types::BIGINT, ['notnull' => false]);
			$t->addIndex(['project_id', 'status'], 'bimcde_pk_proj');
			$changed = true;
		}
		if (!$schema->hasTable('bimcde_pkg_items')) {
			$t = $schema->createTable('bimcde_pkg_items');
			$t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
			$t->setPrimaryKey(['id']);
			$t->addColumn('package_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('container_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			$t->addColumn('team_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
			// congelados no envio do pacote: a revisão compartilhada e o conteúdo que será decidido
			$t->addColumn('rev_number', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('fileid', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
			$t->addColumn('size', Types::BIGINT, ['notnull' => false]);
			$t->addColumn('ext', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => '']);
			// preenchidos no commit da aceitação, que grava todos os itens numa só transação
			$t->addColumn('published_rev', Types::INTEGER, ['notnull' => false]);
			$t->addColumn('published_fileid', Types::BIGINT, ['notnull' => false]);
			// id do contêiner enquanto o pacote está em andamento, NULL depois; coluna única na chave porque o
			// Oracle trata uma chave composta com NULL em parte das colunas como duplicada
			$t->addColumn('open_container', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
			$t->addUniqueIndex(['package_id', 'container_id'], 'bimcde_pi_pc');
			$t->addUniqueIndex(['open_container'], 'bimcde_pi_open');
			$changed = true;
		}
		return $changed ? $schema : null;
	}
}
