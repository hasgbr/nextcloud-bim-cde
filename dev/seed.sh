#!/usr/bin/env bash
# =============================================================================
# Dados de exemplo para a instância de DESENVOLVIMENTO (etapa 0.3).
#
# - 13 contas fictícias (+ admin = 14) com e-mail @example.test e idiomas alternados pt_BR/en;
# - a conta de serviço `cde` com uma estrutura "legada" que imita uma pasta de obra comum:
#     Obras/Obra Legada/{ARQ,EST,ELE,HID}/…  compartilhada com o grupo `legado-todos` (edição);
# - arquivos de tests/fixtures (gerados por dev/tools/gen-fixtures.py, CC0).
#
# Idempotente: pode rodar várias vezes (não recria usuários, não reenvia arquivos já presentes,
# não duplica o compartilhamento). Requer root e a instância de dev no ar (dev/start.sh).
# Senha de todas as contas: DEV_USER_PASS em $CRED_FILE. NUNCA usar fora do ambiente de dev.
# =============================================================================
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CRED_FILE="${CRED_FILE:-$HOME/.nc-dev-credentials}"
# shellcheck disable=SC1090
source "$CRED_FILE"
NC_URL="${NC_URL:-http://localhost:8080}"
OCC="$REPO_DIR/dev/occ"
FIX="$REPO_DIR/tests/fixtures"

log() { printf '\033[1;34m[seed]\033[0m %s\n' "$*"; }
[[ $EUID -eq 0 ]] || { echo "Execute como root." >&2; exit 1; }
curl -sf "$NC_URL/status.php" >/dev/null || { echo "Nextcloud fora do ar; rode dev/start.sh" >&2; exit 1; }

# uid | nome exibido | idioma | grupos extras (vírgula)
USERS=(
  "cde|Conta de serviço CDE|pt_BR|"
  "gestor1|Gestor Exemplo|pt_BR|legado-todos"
  "contratante1|Contratante Exemplo|en|legado-todos"
  "coord1|Coordenação Exemplo|pt_BR|legado-todos"
  "arq_lider|Líder Arquitetura|en|legado-todos"
  "arq1|Arquiteto Exemplo|en|legado-todos"
  "est_lider|Líder Estrutura|pt_BR|legado-todos"
  "est1|Engenheiro Estrutural|en|legado-todos"
  "ele_lider|Líder Elétrica|en|legado-todos"
  "ele1|Eletricista Exemplo|pt_BR|legado-todos"
  "hid1|Hidráulica Exemplo|pt_BR|legado-todos"
  "leitor1|Leitor Exemplo|en|"
  "externo1|Externo Sem Obra|pt_BR|"
)

# --- 1. Contas -----------------------------------------------------------------
log "Contas"
# A conta `cde` do seed tem senha conhecida (a estrutura legada é criada por WebDAV como ela): desliga a
# criação automática e protegida da conta de serviço (ADR-009), que o app faz ao ser ativado.
$OCC config:app:set bimcde auto_provision --value=0 >/dev/null 2>&1 || true
$OCC group:info legado-todos >/dev/null 2>&1 || $OCC group:add --display-name "Obra Legada – todos" legado-todos >/dev/null
for row in "${USERS[@]}"; do
  IFS='|' read -r uid name lang groups <<<"$row"
  if ! $OCC user:info "$uid" >/dev/null 2>&1; then
    NC_PASS="$DEV_USER_PASS" $OCC user:add --password-from-env --display-name "$name" \
      --email "${uid}@example.test" "$uid" >/dev/null
    echo "  + $uid"
  fi
  $OCC user:setting "$uid" core lang "$lang" >/dev/null
  $OCC user:setting "$uid" core locale "$lang" >/dev/null
  IFS=',' read -r -a gl <<<"$groups"
  for g in "${gl[@]}"; do
    [[ -n "$g" ]] && $OCC group:adduser "$g" "$uid" >/dev/null 2>&1 || true
  done
done

# --- 2. Estrutura legada na conta cde (via WebDAV, como o próprio cde) ---------
log "Estrutura legada em cde:/Obras/Obra Legada"
DAV="$NC_URL/remote.php/dav/files/cde"
AUTH=(-u "cde:$DEV_USER_PASS")
enc() { python3 -c 'import sys,urllib.parse;print(urllib.parse.quote(sys.argv[1]))' "$1"; }
mkcol() {  # cria a pasta se não existir (405 = já existe)
  local code; code=$(curl -s -o /dev/null -w '%{http_code}' "${AUTH[@]}" -X MKCOL "$DAV/$(enc "$1")")
  [[ "$code" == 201 || "$code" == 405 ]] || { echo "MKCOL $1 → $code" >&2; exit 1; }
}
put() {  # envia o arquivo só se ainda não existir (evita versões a cada execução)
  local src="$1" dst="$2" code
  code=$(curl -s -o /dev/null -w '%{http_code}' "${AUTH[@]}" -I "$DAV/$(enc "$dst")")
  [[ "$code" == 200 ]] && return 0
  code=$(curl -s -o /dev/null -w '%{http_code}' "${AUTH[@]}" -T "$src" "$DAV/$(enc "$dst")")
  [[ "$code" == 201 || "$code" == 204 ]] || { echo "PUT $dst → $code" >&2; exit 1; }
  echo "  + $dst"
}
ROOT="Obras/Obra Legada"
for d in "Obras" "$ROOT" "$ROOT/ARQ" "$ROOT/ARQ/Pranchas" "$ROOT/EST" "$ROOT/ELE" "$ROOT/HID"; do mkcol "$d"; done
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
printf 'Memorial descritivo de hidráulica (fictício).\nObra Exemplo – dados de teste.\n' >"$TMP/memorial-hid.txt"
put "$FIX/ifc/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc" "$ROOT/ARQ/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc"
put "$FIX/pdf/OBR1-ARQ-ZZ-00-DR-A-0001.pdf" "$ROOT/ARQ/Pranchas/OBR1-ARQ-ZZ-00-DR-A-0001.pdf"
put "$FIX/ifc/OBR1-EST-ZZ-ZZ-M3-S-0001.ifc" "$ROOT/EST/OBR1-EST-ZZ-ZZ-M3-S-0001.ifc"
put "$FIX/ifc/OBR1-ELE-ZZ-ZZ-M3-E-0001.ifc" "$ROOT/ELE/OBR1-ELE-ZZ-ZZ-M3-E-0001.ifc"
put "$TMP/memorial-hid.txt" "$ROOT/HID/memorial-hid.txt"

# --- 3. Compartilhamento com o grupo (edição, sem reshare) ---------------------
log "Compartilhamento de '$ROOT' com legado-todos"
OCS="$NC_URL/ocs/v2.php/apps/files_sharing/api/v1/shares"
existing=$(curl -sf "${AUTH[@]}" -H 'OCS-APIRequest: true' -H 'Accept: application/json' \
  "$OCS?path=/$(enc "$ROOT")" | jq '[.ocs.data[] | select(.share_type==1 and .share_with=="legado-todos")] | length')
if [[ "$existing" == 0 ]]; then
  curl -sf "${AUTH[@]}" -H 'OCS-APIRequest: true' -H 'Accept: application/json' -X POST "$OCS" \
    --data-urlencode "path=/$ROOT" -d shareType=1 -d shareWith=legado-todos -d permissions=15 \
    | jq -e '.ocs.meta.statuscode == 200' >/dev/null
  echo "  + share criado (permissões 15 = ler/editar/criar/excluir)"
fi

log "Pronto. Usuários: $($OCC user:list --output=json | jq length)"
