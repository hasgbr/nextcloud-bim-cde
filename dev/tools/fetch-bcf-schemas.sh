#!/usr/bin/env bash
# Baixa os JSON Schemas da BCF-API 3.0 (buildingSMART, CC BY-ND 4.0) para tests/contract/schemas/.
# Não são versionados no repositório (licença); o commit é fixo e o sha256 de cada arquivo é conferido
# contra tests/contract/schemas.sha256. Uso: dev/tools/fetch-bcf-schemas.sh [--update-manifest]
set -euo pipefail
# shellcheck source=dev/tools/lib-fetch.sh
source "$(dirname "$0")/lib-fetch.sh"
COMMIT=701e5ceb3548
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DEST="$ROOT/tests/contract/schemas"
MANIFEST="$ROOT/tests/contract/schemas.sha256"
mkdir -p "$DEST"
LIST_JSON="$(mktemp)"
trap 'rm -f "$LIST_JSON"' EXIT
fetch_retry "$LIST_JSON" "https://data.jsdelivr.com/v1/packages/gh/buildingSMART/BCF-API@$COMMIT?structure=flat"
list="$(python3 -c 'import json,sys
for f in json.load(sys.stdin)["files"]:
    n=f["name"]
    if n.startswith("/Schemas/") and n.endswith(".json"): print(n[len("/Schemas/"):])' < "$LIST_JSON")"
[ -n "$list" ] || { echo "lista de schemas vazia" >&2; exit 1; }
while IFS= read -r rel; do
	mkdir -p "$DEST/$(dirname "$rel")"
	fetch_retry "$DEST/$rel" \
		"https://raw.githubusercontent.com/buildingSMART/BCF-API/$COMMIT/Schemas/$rel" \
		"https://cdn.jsdelivr.net/gh/buildingSMART/BCF-API@$COMMIT/Schemas/$rel"
done <<< "$list"
if [ "${1:-}" = "--update-manifest" ]; then
	(cd "$DEST" && find . -name '*.json' | sort | xargs sha256sum) > "$MANIFEST"
	echo "manifesto atualizado ($(wc -l < "$MANIFEST") arquivos)"
else
	(cd "$DEST" && sha256sum --quiet -c "$MANIFEST")
	echo "schemas ok ($(wc -l < "$MANIFEST") arquivos)"
fi
