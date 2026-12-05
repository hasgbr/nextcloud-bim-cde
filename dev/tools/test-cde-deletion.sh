#!/usr/bin/env bash
# Teste DESTRUTIVO da trava contra a exclusão da conta dona (etapa 1.10 / revisão da fase 1).
# Tenta excluir a conta de serviço real (`cde`) pelas três vias (occ, OCS e API de usuários) e
# confere que nada mudou; depois exercita a destrava em 2 etapas, que EXCLUI a conta de verdade.
#
# SÓ roda em instância descartável: exige CI=1 (job de integração, efêmero) ou BIMCDE_DISPOSABLE=1.
# Nunca rode contra a instância de dev principal nem contra produção.
# Requer: root (usa dev/occ), NC_URL, ADMIN_PASS, DEV_USER_PASS, o seed aplicado e o app habilitado.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."

if [[ "${CI:-}" != "1" && "${CI:-}" != "true" && "${BIMCDE_DISPOSABLE:-}" != "1" ]]; then
	echo "RECUSADO: este teste exclui a conta cde. Só roda em instância descartável (CI=1 ou BIMCDE_DISPOSABLE=1)." >&2
	exit 2
fi
: "${NC_URL:?}" "${ADMIN_PASS:?}" "${DEV_USER_PASS:?}"
DATA="${DATA_DIR:-/var/www/nc-data}"
OCC=(dev/occ)
fail() { echo "FALHOU: $*" >&2; exit 1; }
ok() { echo "ok: $*"; }

# Fotografia do que a exclusão destruiria: sha256 dos arquivos e da lixeira da conta, mais o que
# um membro (ele1) enxerga pelos shares (WebDAV).
snapshot() {
	{
		(cd "$DATA/cde" && { find files files_trashbin files_versions -type f 2>/dev/null || true; } | LC_ALL=C sort | xargs -r -d '\n' sha256sum)
		curl -s -u "ele1:$DEV_USER_PASS" -X PROPFIND -H 'Depth: 1' "$NC_URL/remote.php/dav/files/ele1/" \
			| grep -o '<d:href>[^<]*</d:href>' | LC_ALL=C sort
	} | sha256sum | cut -d' ' -f1
}
files_count() { (cd "$DATA/cde/files" && find . -type f | wc -l); }

user_exists() { "${OCC[@]}" user:info cde >/dev/null 2>&1; }
ocs_delete() {
	curl -s -o /tmp/cde-ocs-body -w '%{http_code}' -u "admin:$ADMIN_PASS" -X DELETE \
		-H 'OCS-APIRequest: true' -H 'Accept: application/json' "$NC_URL/ocs/v2.php/cloud/users/cde"
}

user_exists || fail "a conta cde não existe (seed aplicado?)"
n_files="$(files_count)"
[[ "$n_files" -gt 0 ]] || fail "a conta cde não tem arquivos (seed aplicado?)"
before="$(snapshot)"
echo "Estado inicial: $n_files arquivos, instantâneo $before"

# 1. occ
set +e
out="$("${OCC[@]}" user:delete cde 2>&1)"; rc=$?
set -e
[[ $rc -ne 0 ]] || fail "occ user:delete cde terminou com sucesso"
echo "$out" | tr -d '[:space:]' | grep -q 'protectedagainstdeletion' || fail "mensagem inesperada do occ: $out"
user_exists || fail "occ excluiu a conta"
ok "occ user:delete bloqueado"

# 2. OCS (o que a interface de usuários e a API de provisionamento usam)
code="$(ocs_delete)"
[[ "$code" == "403" ]] || fail "OCS DELETE devolveu $code (esperado 403): $(cat /tmp/cde-ocs-body)"
grep -q 'protected against deletion' /tmp/cde-ocs-body || fail "mensagem inesperada do OCS"
user_exists || fail "OCS excluiu a conta"
ok "OCS DELETE bloqueado (403)"

# 3. nada mudou: arquivos, lixeira, versões e shares
[[ "$(files_count)" == "$n_files" ]] || fail "a contagem de arquivos mudou"
[[ "$(snapshot)" == "$before" ]] || fail "o instantâneo (sha256, lixeira, shares) mudou"
ok "arquivos, lixeira e shares intactos (sha256)"

# 4. destrava em 2 etapas: sem o código correto não libera
set +e
"${OCC[@]}" bimcde:protection:confirm ERRADO000000 >/dev/null 2>&1; rc=$?
set -e
[[ $rc -ne 0 ]] || fail "confirm com código errado foi aceito"
[[ "$(ocs_delete)" == "403" ]] || fail "a exclusão passou sem a destrava"
ok "código errado não libera"

out="$("${OCC[@]}" bimcde:protection:unlock cde --reason 'teste destrutivo em instância descartável (CI)')"
code_txt="$(echo "$out" | grep -oE '\b[A-Z0-9]{12}\b' | head -1 || true)"
[[ -n "$code_txt" ]] || fail "o unlock não imprimiu o código: $out"
[[ "$(ocs_delete)" == "403" ]] || fail "unlock sem confirm já liberou a exclusão"
"${OCC[@]}" bimcde:protection:confirm "$code_txt" >/dev/null
# O AppConfig guarda a configuração em cache local por 3 s e o occ não invalida o cache do
# servidor web (LESSONS [1.9]): a liberação gravada pelo occ só vale no Apache depois dessa janela.
sleep 4
ok "unlock + confirm"

# 5. a exclusão liberada vale uma vez
code="$(ocs_delete)"
[[ "$code" == "200" ]] || fail "a exclusão liberada devolveu $code: $(cat /tmp/cde-ocs-body)"
user_exists && fail "a conta cde ainda existe depois da exclusão liberada"
ok "exclusão liberada executada uma vez (a conta cde foi removida desta instância descartável)"

echo "Teste destrutivo concluído. (Que a liberação vale uma exclusão só: AccountDeletionLockTest.)"
