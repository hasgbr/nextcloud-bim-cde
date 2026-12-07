<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\BimCde\Tests\Server;

use OCA\BimCde\Db\Project;
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Db\ProjectShareMapper;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\ProjectService;
use OCA\BimCde\Service\ServiceAccount;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Server;
use OCP\Share\IManager as IShareManager;

/**
 * Obras de teste com código aleatório (`T` + 6 hex) e limpeza completa no fim: shares, grupos,
 * pasta na conta de serviço e linhas. A conta de serviço em si nunca é alterada.
 */
trait CreatesProjects {
	/** @var array<int, string> id → código das obras a limpar */
	private array $created = [];

	private static function code(): string {
		return 'T' . strtoupper(bin2hex(random_bytes(3)));
	}

	protected function createProject(?string $code = null, ?ProjectService $svc = null): Project {
		$p = ($svc ?? Server::get(ProjectService::class))->create($code ?? self::code(), 'Obra de teste', 'iso-ptbr', 'gestor1');
		$this->created[$p->getId()] = $p->getCode();
		return $p;
	}

	/** Registra para limpeza uma obra criada por outro caminho (ex.: comando occ). */
	private function track(string $code): Project {
		$p = Server::get(ProjectMapper::class)->findByCode($code);
		$this->created[$p->getId()] = $p->getCode();
		return $p;
	}

	private function cleanupProjects(): void {
		$db = Server::get(IDBConnection::class);
		$shares = Server::get(IShareManager::class);
		$groups = Server::get(IGroupManager::class);
		foreach ($this->created as $pid => $code) {
			foreach (Server::get(ProjectShareMapper::class)->findByProject($pid) as $row) {
				try {
					$shares->deleteShare($shares->getShareById('ocinternal:' . $row->getNcShareId()));
				} catch (\Throwable) {
				}
			}
			$home = Server::get(ServiceAccount::class)->folder();
			if ($home->nodeExists('CDE/' . $code)) {
				$home->get('CDE/' . $code)->delete();
			}
			// apontamentos (sem chaves estrangeiras): filhos pelo GUID, depois os da própria obra
			$guids = $db->getQueryBuilder();
			$guids->select('guid')->from('bimcde_topics')->where($guids->expr()->eq('project_id', $guids->createNamedParameter($pid, IQueryBuilder::PARAM_INT)));
			$res = $guids->executeQuery();
			$topicGuids = $res->fetchFirstColumn();
			$res->closeCursor();
			foreach (array_chunk($topicGuids, 500) as $chunk) {
				foreach (['bimcde_topic_files', 'bimcde_comments', 'bimcde_viewpoints', 'bimcde_doc_refs', 'bimcde_related_topics'] as $t) {
					$qb = $db->getQueryBuilder();
					$qb->delete($t)->where($qb->expr()->in('topic_guid', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
				}
			}
			foreach (['bimcde_topics', 'bimcde_proj_extensions', 'bimcde_topic_events'] as $t) {
				$qb = $db->getQueryBuilder();
				$qb->delete($t)->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
			// contêineres e o histórico de revisões (sem chaves estrangeiras), depois o que é por obra
			$cids = $db->getQueryBuilder();
			$cids->select('id')->from('bimcde_containers')->where($cids->expr()->eq('project_id', $cids->createNamedParameter($pid, IQueryBuilder::PARAM_INT)));
			$res = $cids->executeQuery();
			$containerIds = $res->fetchFirstColumn();
			$res->closeCursor();
			foreach (array_chunk($containerIds, 500) as $chunk) {
				$qb = $db->getQueryBuilder();
				$qb->delete('bimcde_container_revisions')->where($qb->expr()->in('container_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
			// pacotes de entrega: itens pelo id do pacote, depois os pacotes da obra
			$pkgs = $db->getQueryBuilder();
			$pkgs->select('id')->from('bimcde_packages')->where($pkgs->expr()->eq('project_id', $pkgs->createNamedParameter($pid, IQueryBuilder::PARAM_INT)));
			$res = $pkgs->executeQuery();
			$packageIds = $res->fetchFirstColumn();
			$res->closeCursor();
			foreach (array_chunk($packageIds, 500) as $chunk) {
				$qb = $db->getQueryBuilder();
				$qb->delete('bimcde_pkg_items')->where($qb->expr()->in('package_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('bimcde_packages')->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
			foreach (['bimcde_reviews', 'bimcde_containers', 'bimcde_suitability_codes', 'bimcde_classifications', 'bimcde_deliverables'] as $t) {
				$qb = $db->getQueryBuilder();
				$qb->delete($t)->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
			foreach (['bimcde_shares', 'bimcde_members', 'bimcde_teams', 'bimcde_acl_rules', 'bimcde_audit'] as $t) {
				$qb = $db->getQueryBuilder();
				$qb->delete($t)->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
			}
			$qb = $db->getQueryBuilder();
			$qb->delete('bimcde_audit_head')->where($qb->expr()->eq('chain_id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
			$qb = $db->getQueryBuilder();
			$qb->delete('bimcde_projects')->where($qb->expr()->eq('id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
			// grupos por último: o listener de exclusão de grupo só reage a obras que ainda existem
			foreach ($groups->search(ManagedGroups::PREFIX . $pid . '-') as $g) {
				$g->delete();
			}
		}
		$this->created = [];
	}
}
