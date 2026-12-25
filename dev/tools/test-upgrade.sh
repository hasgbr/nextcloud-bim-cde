#!/usr/bin/env bash
# Teste de atualização (etapa 7.3): instala uma versão JÁ PUBLICADA do app (pacote da release),
# cria dados com ela, troca pelo código atual do repositório, roda `occ upgrade` e confere que
# os dados e as migrations continuam íntegros.
#
#   dev/tools/test-upgrade.sh <tag> [<versão-do-pacote>]     ex.: dev/tools/test-upgrade.sh v0.5 0.5.0
#
# DESTRUTIVO PARA O ESTADO DO APP: precisa de uma instância recém-criada em que o app AINDA NÃO foi
# habilitado (CI: logo depois de `dev/setup-nextcloud.sh` e `dev/seed.sh`; local: `dev/reset.sh --yes`
# e `dev/seed.sh`). Recusa rodar sem `CI=1` ou `BIMCDE_DISPOSABLE=1` e recusa se o app já foi instalado
# (uma versão antiga sobre um banco com migrations mais novas não prova nada).
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/../.."
REPO_DIR="$(pwd)"
TAG="${1:?uso: $0 <tag> [<versão-do-pacote>]}"
VER="${2:-}"
if [[ -z "$VER" ]]; then
	VER="${TAG#v}"
	[[ "$VER" =~ ^[0-9]+\.[0-9]+$ ]] && VER="$VER.0"
fi
GITHUB_REPO="${GITHUB_REPOSITORY:-hasgbr/nextcloud-bim-cde}"
APPS_DIR="${NC_APPS_DIR:-/var/www/nextcloud/custom_apps}"
OCC="$REPO_DIR/dev/occ"

if [[ "${CI:-}" != "1" && "${CI:-}" != "true" && "${BIMCDE_DISPOSABLE:-}" != "1" ]]; then
	echo "Recusado: defina BIMCDE_DISPOSABLE=1 (ou CI=1) para confirmar que a instância é descartável." >&2
	exit 2
fi
[[ $EUID -eq 0 ]] || { echo "Execute como root." >&2; exit 1; }
if [[ -n "$("$OCC" config:app:get bimcde installed_version 2>/dev/null || true)" ]]; then
	echo "O app já está instalado nesta instância. Recrie-a (dev/reset.sh --yes e dev/seed.sh) e rode de novo." >&2
	exit 2
fi
CRED_FILE="${CRED_FILE:-$HOME/.nc-dev-credentials}"
if [[ -r "$CRED_FILE" ]]; then
	set -a
	# shellcheck disable=SC1090
	source "$CRED_FILE"
	set +a
fi
: "${NC_URL:=http://localhost:8080}"
# usuário:senha numa variável só (a regra curl-auth-user do gitleaks reconhece `-u "usuario:${SENHA:-}"` inline)
API_AUTH="gestor1:${DEV_USER_PASS:-}"

step() { printf '\n== %s\n' "$*"; }
fail() { echo "FALHOU: $*" >&2; exit 1; }

NEW_VERSION="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$REPO_DIR/appinfo/info.xml" | head -1)"
step "Pacote $TAG ($VER) → código atual ($NEW_VERSION)"

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
base="https://github.com/$GITHUB_REPO/releases/download/$TAG"
curl -fsSL -o "$WORK/pkg.tar.gz" "$base/bimcde-$VER.tar.gz"
curl -fsSL -o "$WORK/pkg.sha256" "$base/bimcde-$VER.tar.gz.sha256"
expected="$(awk '{print $1}' "$WORK/pkg.sha256")"
actual="$(sha256sum "$WORK/pkg.tar.gz" | awk '{print $1}')"
[[ "$expected" == "$actual" ]] || fail "sha256 do pacote não confere ($expected × $actual)"
echo "sha256 ok: $actual"
# (lista em arquivo: `grep -q` fecharia o pipe antes de o tar terminar e o pipefail acusaria falha)
tar tzf "$WORK/pkg.tar.gz" >"$WORK/list.txt"
grep -q '^bimcde/appinfo/info.xml$' "$WORK/list.txt" || fail "layout inesperado do pacote"

step "Instalando a versão antiga"
# o setup de dev aponta custom_apps/bimcde para o repositório: guarda e troca por uma cópia real
LINK_TARGET=""
if [[ -L "$APPS_DIR/bimcde" ]]; then
	LINK_TARGET="$(readlink "$APPS_DIR/bimcde")"
	rm "$APPS_DIR/bimcde"
elif [[ -e "$APPS_DIR/bimcde" ]]; then
	fail "$APPS_DIR/bimcde existe e não é um link; remova antes"
fi
tar -xzf "$WORK/pkg.tar.gz" -C "$APPS_DIR"
chown -R www-data:www-data "$APPS_DIR/bimcde"
OLD_VERSION="$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$APPS_DIR/bimcde/appinfo/info.xml" | head -1)"
echo "versão do pacote: $OLD_VERSION"
[[ "$OLD_VERSION" == "$VER" ]] || fail "o pacote diz $OLD_VERSION, esperado $VER"
# a criação automática da conta (versões novas) não vale aqui: a conta `cde` vem do seed
"$OCC" config:app:set bimcde auto_provision --value=0 >/dev/null
"$OCC" app:enable bimcde

step "Criando dados com a versão $OLD_VERSION"
"$OCC" bimcde:project:create UPG1 "Obra Exemplo Upgrade" --description "dados do teste de atualização"
"$OCC" bimcde:member:add UPG1 gestor1 admin
"$OCC" bimcde:member:add UPG1 ele1 team_member --team=ELE
"$OCC" bimcde:member:add UPG1 leitor1 reader
# obra em modo legado (estrutura do seed) para exercitar também a camada 2
"$OCC" bimcde:project:import-legacy cde "Obras/Obra Legada" UPG2 --map ARQ=ARQ --map EST=EST --map ELE=ELE --map HID=HID
"$OCC" bimcde:project:list --json >"$WORK/before.json"
python3 - "$WORK/before.json" <<'PY' || exit 1
import json, sys
codes = {p['code'] for p in json.load(open(sys.argv[1]))}
assert {'UPG1', 'UPG2'} <= codes, codes
print('antes:', sorted(codes))
PY
# um apontamento pela API (título só ASCII: a API devolve JSON com acentos escapados, \u00e7, e a conferência abaixo usa grep; existe a partir da 0.3; em versões anteriores a rota não existe e segue sem ele)
TOPIC_STATUS="$(curl -s -o "$WORK/topic.json" -w '%{http_code}' -u "$API_AUTH" -H 'OCS-APIREQUEST: true' -H 'Content-Type: application/json' \
	-X POST "$NC_URL/index.php/apps/bimcde/bcf/3.0/projects/UPG1/topics" -d '{"title":"Apontamento do teste de atualizacao","topic_type":"clash"}' || true)"
echo "criação de apontamento na versão antiga: HTTP $TOPIC_STATUS"

step "Trocando pelo código atual e rodando occ upgrade"
rm -rf "$APPS_DIR/bimcde"
ln -s "$REPO_DIR" "$APPS_DIR/bimcde"
"$OCC" upgrade 2>&1 | tee "$WORK/upgrade.log"
if [[ "$OLD_VERSION" == "$NEW_VERSION" ]]; then
	# o código atual ainda não subiu de versão (a versão só muda na release): não há migration a rodar,
	# mas os dados e o app precisam continuar funcionando com o código novo
	echo "(mesma versão: o occ upgrade não tem o que atualizar; seguem as conferências de dados)"
else
	grep -qi "update successful" "$WORK/upgrade.log" || fail "occ upgrade não terminou com sucesso"
fi

step "Conferindo o resultado"
installed="$("$OCC" config:app:get bimcde installed_version)"
[[ "$installed" == "$NEW_VERSION" ]] || fail "versão instalada $installed, esperado $NEW_VERSION"
echo "versão instalada: $installed"
"$OCC" app:list 2>/dev/null | grep -q "bimcde: $NEW_VERSION" || fail "o app não está habilitado na versão atual"
status="$("$OCC" migrations:status bimcde 2>&1)"
echo "$status" | grep -E "Pending|Current|Latest" || true
echo "$status" | grep -Ei "pending migrations" | grep -Eq ":\s*(None|0)\s*$" || fail "ainda há migrations pendentes"

"$OCC" bimcde:project:list --json >"$WORK/after.json"
python3 - "$WORK/before.json" "$WORK/after.json" <<'PY' || exit 1
import json, sys
before = {p['code']: p for p in json.load(open(sys.argv[1]))}
after = {p['code']: p for p in json.load(open(sys.argv[2]))}
assert set(before) <= set(after), ('obras sumiram', set(before) - set(after))
for code, p in before.items():
    for key in ('id', 'name', 'mode'):
        assert p.get(key) == after[code].get(key), (code, key, p.get(key), after[code].get(key))
print('depois:', sorted(after), '— nada mudou nas obras existentes')
PY

# A atualização só AGENDA a reconciliação (passo post-migration, P.1): estrutura que mudou de uma versão para
# outra (ex.: grupos por papel no lugar de `-gestao`, ADR-011) é corrigida quando ela roda, no próximo cron
# ou com `occ bimcde:reconcile`. Por isso a conferência de consistência vem DEPOIS dela. Antes, o acesso de
# quem já participava tem de continuar valendo (é o que vale na janela entre atualizar e a reconciliação).
if [[ "$OLD_VERSION" != "$NEW_VERSION" ]]; then
	pending="$("$OCC" config:app:get bimcde reconcile_pending 2>/dev/null || true)"
	[[ -n "$pending" ]] || fail "a atualização não agendou a reconciliação (reconcile_pending vazio)"
	"$OCC" bimcde:access:check ele1 UPG1 "WIP/ELE" >/dev/null || fail "access:check falhou para um membro da obra antiga antes da reconciliação"
	step "Reconciliação agendada pela atualização (occ bimcde:reconcile)"
	# sai com 1 quando corrigiu algo (esperado aqui); o que importa é não haver erro e a pendência sumir
	"$OCC" bimcde:reconcile --json >"$WORK/reconcile.json" || true
	python3 - "$WORK/reconcile.json" <<'PY' || exit 1
import json, sys
r = json.load(open(sys.argv[1]))
assert not r['errors'], ('reconciliação com erro', r['errors'])
print('reconciliação: corrigido', {k: len(v) for k, v in r['iso'].items()}, '— integridade', r['integrity'])
PY
	[[ -z "$("$OCC" config:app:get bimcde reconcile_pending 2>/dev/null || true)" ]] || fail "a reconciliação rodou mas continua pendente"
fi

"$OCC" bimcde:consistency:check UPG1 || fail "consistency:check acusou problema na obra criada pela versão antiga"
"$OCC" bimcde:audit:verify || fail "a cadeia de auditoria não verifica depois da atualização"
"$OCC" bimcde:integrity:verify UPG1 || fail "integrity:verify acusou problema"
"$OCC" bimcde:access:check ele1 UPG1 "WIP/ELE" >/dev/null || fail "access:check falhou para um membro da obra antiga"

# a API enxerga as obras antigas (sessão básica com OCS-APIREQUEST)
codes="$(curl -fsS -u "$API_AUTH" -H 'OCS-APIREQUEST: true' -H 'Accept: application/json' "$NC_URL/ocs/v2.php/apps/bimcde/api/v1/projects?format=json")"
echo "$codes" | grep -q '"UPG1"' || fail "a API não lista a obra UPG1 depois da atualização"
if [[ "$TOPIC_STATUS" == "201" ]]; then
	list="$(curl -fsS -u "$API_AUTH" -H 'OCS-APIREQUEST: true' -H 'Accept: application/json' "$NC_URL/index.php/apps/bimcde/bcf/3.0/projects/UPG1/topics")"
	echo "$list" | grep -q 'Apontamento do teste de atualizacao' || fail "o apontamento criado pela versão antiga sumiu"
	echo "apontamento preservado"
fi

# a atualização é reexecutável: sem nada a fazer, sai com sucesso e não muda a versão
"$OCC" upgrade >/dev/null 2>&1 || true
[[ "$("$OCC" config:app:get bimcde installed_version)" == "$NEW_VERSION" ]] || fail "segunda execução do upgrade mudou a versão"

step "OK: $OLD_VERSION → $NEW_VERSION sem perda de dados"
[[ -n "$LINK_TARGET" ]] && echo "(o link original custom_apps/bimcde → $LINK_TARGET foi trocado pelo do repositório atual)"
exit 0
