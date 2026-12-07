#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Remove as obras de teste e2e (código E2E*) e o grupo de criadores usado pelo e2e.
# Uso: e2e-cleanup.sh [CÓDIGO] [GRUPO]. Roda como root (usa dev/occ). Nunca toca em "Obra Legada".
set -euo pipefail
cd "$(dirname "$0")/../.."
CODE="${1:-}"
GROUP="${2:-bimcdee2e-criadores}"
php_code=$(cat <<'PHP'
<?php
use OCA\BimCde\Db\ProjectMapper;
use OCA\BimCde\Service\ManagedGroups;
use OCA\BimCde\Service\ServiceAccount;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\IGroupManager;
use OCP\Server;
use OCP\Share\IManager;
$code = getenv('E2E_CODE');
if (!preg_match('/^E2E[0-9A-F]{4}$/', (string)$code)) { echo "código inválido\n"; exit(0); }
$p = null;
try { $p = Server::get(ProjectMapper::class)->findByCode($code); } catch (\Throwable) { exit(0); }
$db = Server::get(IDBConnection::class);
$shares = Server::get(IManager::class);
$pid = $p->getId();
$qb = $db->getQueryBuilder();
$rows = $qb->select('nc_share_id')->from('bimcde_shares')->where($qb->expr()->eq('project_id', $qb->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeQuery()->fetchAll();
foreach ($rows as $r) { try { $shares->deleteShare($shares->getShareById('ocinternal:' . $r['nc_share_id'])); } catch (\Throwable) {} }
$home = Server::get(ServiceAccount::class)->folder();
if ($home->nodeExists('CDE/' . $code)) { $home->get('CDE/' . $code)->delete(); }
// apontamentos: filhos pelo GUID, depois os da própria obra
$gq = $db->getQueryBuilder();
$guids = $gq->select('guid')->from('bimcde_topics')->where($gq->expr()->eq('project_id', $gq->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeQuery()->fetchFirstColumn();
foreach (array_chunk($guids, 500) as $chunk) {
	foreach (['bimcde_topic_files', 'bimcde_comments', 'bimcde_viewpoints', 'bimcde_doc_refs', 'bimcde_related_topics'] as $t) {
		$q = $db->getQueryBuilder();
		$q->delete($t)->where($q->expr()->in('topic_guid', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_STR_ARRAY)))->executeStatement();
	}
}
foreach (['bimcde_topics', 'bimcde_proj_extensions', 'bimcde_topic_events'] as $t) {
	$q = $db->getQueryBuilder();
	$q->delete($t)->where($q->expr()->eq('project_id', $q->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
}
// contêineres (fase 5): o histórico de revisões pelo id do contêiner, depois as tabelas da obra
$cq = $db->getQueryBuilder();
$cids = $cq->select('id')->from('bimcde_containers')->where($cq->expr()->eq('project_id', $cq->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeQuery()->fetchFirstColumn();
foreach (array_chunk($cids, 500) as $chunk) {
	$q = $db->getQueryBuilder();
	$q->delete('bimcde_container_revisions')->where($q->expr()->in('container_id', $q->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)))->executeStatement();
}
foreach (['bimcde_reviews', 'bimcde_containers', 'bimcde_suitability_codes', 'bimcde_classifications', 'bimcde_deliverables'] as $t) {
	$q = $db->getQueryBuilder();
	$q->delete($t)->where($q->expr()->eq('project_id', $q->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
}
foreach (['bimcde_shares', 'bimcde_members', 'bimcde_teams', 'bimcde_acl_rules', 'bimcde_audit'] as $t) {
	$q = $db->getQueryBuilder();
	$q->delete($t)->where($q->expr()->eq('project_id', $q->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
}
$q = $db->getQueryBuilder();
$q->delete('bimcde_audit_head')->where($q->expr()->eq('chain_id', $q->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
$q = $db->getQueryBuilder();
$q->delete('bimcde_projects')->where($q->expr()->eq('id', $q->createNamedParameter($pid, IQueryBuilder::PARAM_INT)))->executeStatement();
// grupos por último: o listener de exclusão de grupo só reage a obras que ainda existem
foreach (Server::get(IGroupManager::class)->search(ManagedGroups::PREFIX . $pid . '-') as $g) { $g->delete(); }
echo "obra $code removida\n";
PHP
)
tmp=$(mktemp /tmp/bimcde-e2e-XXXXXX.php)
printf '%s\n' "$php_code" > "$tmp"
chmod 644 "$tmp"
if [ -n "$CODE" ]; then
	E2E_CODE="$CODE" runuser -u www-data -- php -r 'require "/var/www/nextcloud/lib/base.php"; include $argv[1];' "$tmp" || true
fi
rm -f "$tmp"
dev/occ config:app:delete bimcde project_creators >/dev/null 2>&1 || true
dev/occ group:delete "$GROUP" >/dev/null 2>&1 || true
