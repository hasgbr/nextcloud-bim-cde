<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_suitability_codes`.
 *
 * @template-extends QBMapper<SuitabilityCode>
 */
class SuitabilityCodeMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_suitability_codes', SuitabilityCode::class);
	}

	/** @return list<SuitabilityCode> códigos próprios da obra, por estado e código */
	public function findByProject(int $projectId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('project_id', $qb->createNamedParameter($projectId, IQueryBuilder::PARAM_INT)))
			->orderBy('state', 'ASC')->addOrderBy('code', 'ASC');
		return $this->findEntities($qb);
	}
}
