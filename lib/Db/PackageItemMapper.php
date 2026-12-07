<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Db;

use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Db\QBMapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/**
 * Acesso à tabela `bimcde_pkg_items`.
 *
 * @template-extends QBMapper<PackageItem>
 */
class PackageItemMapper extends QBMapper {
	public function __construct(IDBConnection $db) {
		parent::__construct($db, 'bimcde_pkg_items', PackageItem::class);
	}

	/** @throws DoesNotExistException */
	public function find(int $id): PackageItem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
		return $this->findEntity($qb);
	}

	/** @return list<PackageItem> os itens do pacote, na ordem em que entraram */
	public function findByPackage(int $packageId): array {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('package_id', $qb->createNamedParameter($packageId, IQueryBuilder::PARAM_INT)))
			->orderBy('id', 'ASC');
		return $this->findEntities($qb);
	}

	/**
	 * Itens de vários pacotes de uma vez (evita uma consulta por pacote na lista).
	 *
	 * @param list<int> $packageIds
	 * @return array<int, list<PackageItem>> por id do pacote
	 */
	public function findByPackages(array $packageIds): array {
		if ($packageIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->in('package_id', $qb->createNamedParameter($packageIds, IQueryBuilder::PARAM_INT_ARRAY)))
			->orderBy('id', 'ASC');
		$out = [];
		foreach ($this->findEntities($qb) as $item) {
			$out[$item->getPackageId()][] = $item;
		}
		return $out;
	}

	/** O item do contêiner num pacote em andamento (a partir do envio), se houver. */
	public function findOpenByContainer(int $containerId): ?PackageItem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('container_id', $qb->createNamedParameter($containerId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('open_container', $qb->createNamedParameter($containerId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/**
	 * Quais destes contêineres estão num pacote em andamento (uma consulta só).
	 *
	 * @param list<int> $containerIds
	 * @return array<int, true> por id do contêiner
	 */
	public function openContainerIds(array $containerIds): array {
		if ($containerIds === []) {
			return [];
		}
		$qb = $this->db->getQueryBuilder();
		$qb->select('open_container')->from($this->getTableName())
			->where($qb->expr()->in('open_container', $qb->createNamedParameter($containerIds, IQueryBuilder::PARAM_INT_ARRAY)));
		$out = [];
		$res = $qb->executeQuery();
		while (($row = $res->fetch()) !== false) {
			$out[(int)$row['open_container']] = true;
		}
		$res->closeCursor();
		return $out;
	}

	public function findInPackage(int $packageId, int $containerId): ?PackageItem {
		$qb = $this->db->getQueryBuilder();
		$qb->select('*')->from($this->getTableName())
			->where($qb->expr()->eq('package_id', $qb->createNamedParameter($packageId, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->eq('container_id', $qb->createNamedParameter($containerId, IQueryBuilder::PARAM_INT)));
		try {
			return $this->findEntity($qb);
		} catch (DoesNotExistException) {
			return null;
		}
	}

	/** Libera o lugar de todos os itens do pacote (decisão final). */
	public function releaseSlots(int $packageId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('open_container', $qb->createNamedParameter(null, IQueryBuilder::PARAM_NULL))
			->where($qb->expr()->eq('package_id', $qb->createNamedParameter($packageId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}

	/**
	 * Grava a publicação do item **uma única vez**: só vale se ele ainda não foi publicado. Duas execuções
	 * que chegam ao commit ao mesmo tempo não registram duas revisões.
	 */
	public function markPublished(int $id, int $rev, int $fileid): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->update($this->getTableName())
			->set('published_rev', $qb->createNamedParameter($rev, IQueryBuilder::PARAM_INT))
			->set('published_fileid', $qb->createNamedParameter($fileid, IQueryBuilder::PARAM_INT))
			->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))
			->andWhere($qb->expr()->isNull('published_rev'));
		return $qb->executeStatement() === 1;
	}

	public function deleteByPackage(int $packageId): void {
		$qb = $this->db->getQueryBuilder();
		$qb->delete($this->getTableName())
			->where($qb->expr()->eq('package_id', $qb->createNamedParameter($packageId, IQueryBuilder::PARAM_INT)));
		$qb->executeStatement();
	}
}
