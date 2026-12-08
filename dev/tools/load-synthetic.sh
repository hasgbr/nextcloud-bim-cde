#!/usr/bin/env bash
# Massa sintética para medir desempenho (etapa 7.1). SOMENTE instância de desenvolvimento ou CI.
#
#   dev/tools/load-synthetic.sh load   [projetos=50] [contêineres=5000] [apontamentos=10000]
#   dev/tools/load-synthetic.sh clean
#   dev/tools/load-synthetic.sh status
#
# Insere linhas direto no banco (PostgreSQL, via `generate_series`), sem criar pastas, grupos nem
# shares: serve para medir consultas e índices, não o fluxo de arquivos. Todas as obras recebem o
# código `PERFnnnn` e os autores/atores `perf-*`, o que permite apagar tudo com `clean` sem tocar em
# dados reais. `PERF_USER=<uid>` inclui esse usuário como administrador das obras sintéticas. Os dados são fictícios e determinísticos (mesma entrada, mesma massa).
set -euo pipefail

if [[ "${CI:-}" != "true" && "${CI:-}" != "1" && "${BIMCDE_DISPOSABLE:-}" != "1" ]]; then
	# A instância de dev local conta como descartável, mas exige confirmação explícita.
	echo "Defina BIMCDE_DISPOSABLE=1 para confirmar que esta instância é descartável (dev/CI)." >&2
	exit 2
fi

PSQL=(sudo -n -u postgres psql nextcloud -v ON_ERROR_STOP=1 -q)
if [[ -n "${PGHOST_OVERRIDE:-}" ]]; then
	PSQL=(psql -h "$PGHOST_OVERRIDE" -v ON_ERROR_STOP=1 -q)
fi
P=oc_bimcde

cmd="${1:-status}"
NPROJ="${2:-50}"
NCONT="${3:-5000}"
NTOP="${4:-10000}"

clean() {
	"${PSQL[@]}" <<SQL
BEGIN;
DELETE FROM ${P}_comments WHERE author LIKE 'perf-%';
DELETE FROM ${P}_topics WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
DELETE FROM ${P}_container_revisions WHERE container_id IN (
	SELECT id FROM ${P}_containers WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%'));
DELETE FROM ${P}_containers WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
DELETE FROM ${P}_audit WHERE actor_uid LIKE 'perf-%';
DELETE FROM ${P}_members WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
DELETE FROM ${P}_teams WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
DELETE FROM ${P}_projects WHERE code LIKE 'PERF%';
COMMIT;
SQL
}

case "$cmd" in
	clean)
		clean
		echo "[synthetic] massa removida"
		;;
	status)
		"${PSQL[@]}" -At <<SQL
SELECT 'projects '||count(*) FROM ${P}_projects WHERE code LIKE 'PERF%';
SELECT 'teams '||count(*) FROM ${P}_teams WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
SELECT 'containers '||count(*) FROM ${P}_containers WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
SELECT 'topics '||count(*) FROM ${P}_topics WHERE project_id IN (SELECT id FROM ${P}_projects WHERE code LIKE 'PERF%');
SELECT 'comments '||count(*) FROM ${P}_comments WHERE author LIKE 'perf-%';
SELECT 'audit '||count(*) FROM ${P}_audit WHERE actor_uid LIKE 'perf-%';
SQL
		;;
	load)
		clean
		NOW=$(date +%s)
		"${PSQL[@]}" <<SQL
BEGIN;
-- Obras
INSERT INTO ${P}_projects (code, name, status, mode, owner_uid, created_at, created_by)
SELECT 'PERF' || lpad(g::text, 4, '0'), 'Obra Sintética ' || g, 'active', 'iso', 'perf-owner', ${NOW}, 'perf-gen'
FROM generate_series(1, ${NPROJ}) g;

-- 4 equipes por obra
INSERT INTO ${P}_teams (project_id, code, name)
SELECT p.id, t.code, t.name
FROM ${P}_projects p
CROSS JOIN (VALUES ('ARQ','Arquitetura'),('EST','Estrutura'),('ELE','Elétrica'),('HID','Hidrossanitário')) AS t(code, name)
WHERE p.code LIKE 'PERF%';

-- 20 membros por obra (usuários fictícios perf-u1..perf-u20)
INSERT INTO ${P}_members (project_id, principal_type, principal_id, role, added_at, added_by)
SELECT p.id, 'user', 'perf-u' || u, 'team_member', ${NOW}, 'perf-gen'
FROM ${P}_projects p CROSS JOIN generate_series(1, 20) u
WHERE p.code LIKE 'PERF%';

-- Usuário real (PERF_USER, opcional) como administrador de todas as obras sintéticas, para
-- medir os endpoints por HTTP com autenticação de verdade.
INSERT INTO ${P}_members (project_id, principal_type, principal_id, role, added_at, added_by)
SELECT p.id, 'user', '${PERF_USER:-}', 'admin', ${NOW}, 'perf-gen'
FROM ${P}_projects p
WHERE p.code LIKE 'PERF%' AND '${PERF_USER:-}' <> '';

-- Contêineres distribuídos uniformemente entre as obras e as 4 equipes
WITH ps AS (
	SELECT id, row_number() OVER (ORDER BY id) AS rn FROM ${P}_projects WHERE code LIKE 'PERF%'
), g AS (
	SELECT n, ((n - 1) % ${NPROJ}) + 1 AS prn FROM generate_series(1, ${NCONT}) n
)
INSERT INTO ${P}_containers (project_id, team_id, container_id, state, shared_rev, published_rev, title,
	created_at, created_by, updated_at, updated_by)
SELECT ps.id,
	(SELECT t.id FROM ${P}_teams t WHERE t.project_id = ps.id ORDER BY t.id OFFSET (g.n % 4) LIMIT 1),
	'PERF-' || lpad(g.n::text, 6, '0'),
	(ARRAY['wip','shared','published','archived'])[1 + (g.n % 4)],
	(g.n % 3), (g.n % 2), 'Contêiner sintético ' || g.n,
	${NOW}, 'perf-gen', ${NOW}, 'perf-gen'
FROM g JOIN ps ON ps.rn = g.prn;

-- Apontamentos: a obra 1 concentra 20% (obra "quente"); o resto é uniforme nas demais
WITH ps AS (
	SELECT id, row_number() OVER (ORDER BY id) AS rn FROM ${P}_projects WHERE code LIKE 'PERF%'
), g AS (
	SELECT n,
		CASE WHEN n <= ${NTOP} / 5 THEN 1
		     ELSE 2 + ((n - 1) % GREATEST(${NPROJ} - 1, 1)) END AS prn
	FROM generate_series(1, ${NTOP}) n
), numbered AS (
	SELECT g.n, ps.id AS project_id,
		row_number() OVER (PARTITION BY ps.id ORDER BY g.n) AS seq
	FROM g JOIN ps ON ps.rn = LEAST(g.prn, ${NPROJ})
)
INSERT INTO ${P}_topics (guid, project_id, seq, server_assigned_id, topic_type, topic_status, title, priority,
	labels, creation_date, creation_author, assigned_to, description, due_date)
SELECT md5('perf-topic-' || n)::uuid::text, project_id, seq, 'PERF-' || lpad(seq::text, 4, '0'),
	(ARRAY['clash','question','request','comment','rfi'])[1 + (n % 5)],
	(ARRAY['open','in_progress','resolved','closed'])[1 + (n % 4)],
	'Apontamento sintético ' || n,
	(ARRAY['low','normal','high','critical'])[1 + (n % 4)],
	('["perf-' || (n % 7) || '"]')::json,
	${NOW} - (n * 60), 'perf-u' || (1 + n % 20), 'perf-u' || (1 + (n * 7) % 20),
	'Descrição sintética do apontamento ' || n,
	CASE WHEN n % 3 = 0 THEN ${NOW} + (n % 90) * 86400 ELSE NULL END
FROM numbered;

-- 2 comentários por apontamento (mínimo 1)
INSERT INTO ${P}_comments (guid, topic_guid, date, author, comment)
SELECT md5('perf-comment-' || t.id || '-' || c)::uuid::text, t.guid, t.creation_date + c, 'perf-u' || (1 + c), 'Comentário sintético'
FROM ${P}_topics t CROSS JOIN generate_series(1, 2) c
WHERE t.creation_author LIKE 'perf-%';

-- Auditoria: ~20 registros por obra (sem selo; chain_id = 0)
INSERT INTO ${P}_audit (project_id, actor_uid, action, object_type, object_id, created_at)
SELECT p.id, 'perf-u' || (1 + a % 20), 'perf.synthetic', 'container', 'PERF-' || a, ${NOW} - a * 30
FROM ${P}_projects p CROSS JOIN generate_series(1, 20) a
WHERE p.code LIKE 'PERF%';
COMMIT;
ANALYZE ${P}_projects, ${P}_teams, ${P}_members, ${P}_containers, ${P}_topics, ${P}_comments, ${P}_audit;
SQL
		echo "[synthetic] massa carregada:"
		"$0" status
		;;
	*)
		echo "uso: $0 load [obras] [contêineres] [apontamentos] | clean | status" >&2
		exit 2
		;;
esac
