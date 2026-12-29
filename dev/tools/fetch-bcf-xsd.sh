#!/usr/bin/env bash
# Baixa os XSD do BCF-XML (buildingSMART) para tests/contract/bcf-xsd/{3.0,2.1}/ e confere o sha256
# de cada um contra tests/contract/bcf-xsd.sha256. Não são versionados no repositório (a licença do
# material da buildingSMART é restritiva; ver LESSONS [3.2]). Os ramos `release_3_0` e `release_2_1`
# podem mudar: o manifesto é a trava (um arquivo diferente reprova o download).
# Uso: dev/tools/fetch-bcf-xsd.sh [--update-manifest]
set -euo pipefail
# shellcheck source=dev/tools/lib-fetch.sh
source "$(dirname "$0")/lib-fetch.sh"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DEST="$ROOT/tests/contract/bcf-xsd"
MANIFEST="$ROOT/tests/contract/bcf-xsd.sha256"
BASE=https://raw.githubusercontent.com/buildingSMART/BCF-XML
mkdir -p "$DEST/3.0" "$DEST/2.1"
for f in documents extensions markup project shared-types version visinfo; do
	fetch_retry "$DEST/3.0/$f.xsd" "$BASE/release_3_0/Schemas/$f.xsd" "https://cdn.jsdelivr.net/gh/buildingSMART/BCF-XML@release_3_0/Schemas/$f.xsd"
done
for f in markup project version visinfo; do
	fetch_retry "$DEST/2.1/$f.xsd" "$BASE/release_2_1/Schemas/$f.xsd" "https://cdn.jsdelivr.net/gh/buildingSMART/BCF-XML@release_2_1/Schemas/$f.xsd"
done
if [ "${1:-}" = "--update-manifest" ]; then
	(cd "$DEST" && find . -name '*.xsd' | sort | xargs sha256sum) > "$MANIFEST"
	echo "manifesto atualizado ($(wc -l < "$MANIFEST") arquivos)"
else
	(cd "$DEST" && sha256sum --quiet -c "$MANIFEST")
	echo "XSD do BCF-XML ok ($(wc -l < "$MANIFEST") arquivos)"
fi
