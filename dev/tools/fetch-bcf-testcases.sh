#!/usr/bin/env bash
# Baixa os arquivos de teste oficiais do BCF-XML (buildingSMART) para tests/contract/bcf-testcases/<versão>/
# e confere o sha256 de cada um contra tests/contract/bcf-testcases.sha256. Não são versionados no
# repositório: a licença do material é CC BY-ND (ver LESSONS [3.2]). Os commits abaixo travam o conteúdo;
# o manifesto é a segunda trava.
# Uso: dev/tools/fetch-bcf-testcases.sh [--update-manifest]
set -euo pipefail
# shellcheck source=dev/tools/lib-fetch.sh
source "$(dirname "$0")/lib-fetch.sh"
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DEST="$ROOT/tests/contract/bcf-testcases"
MANIFEST="$ROOT/tests/contract/bcf-testcases.sha256"
REPO=https://github.com/buildingSMART/BCF-XML.git
# release_3_0 traz os casos v2.0, v2.1 e v3.0; release_2_1 não acrescenta arquivos novos de v2.1 em .bcfzip
SHA_30=bc48611d0d7a1587f028a2b69677a1aafd5cd0a8
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
git init -q "$TMP/repo"
git -C "$TMP/repo" remote add origin "$REPO"
retry_cmd git -C "$TMP/repo" fetch -q --depth 1 origin "$SHA_30"
git -C "$TMP/repo" checkout -q FETCH_HEAD
rm -rf "$DEST"
mkdir -p "$DEST"
cd "$TMP/repo/Test Cases"
# um nível por versão; o nome vira "<pasta-do-caso>__<arquivo>" para não colidir
find . \( -name '*.bcf' -o -name '*.bcfzip' \) -not -path '*/unzipped/*' -print0 | while IFS= read -r -d '' f; do
	rel="${f#./}"
	ver="${rel%%/*}"
	case "$ver" in v2.0 | v2.1 | v3.0) ;; *) continue ;; esac
	flat="$(echo "${rel#*/}" | tr '/ ' '__')"
	mkdir -p "$DEST/$ver"
	cp "$f" "$DEST/$ver/$flat"
done
if [ "${1:-}" = "--update-manifest" ]; then
	(cd "$DEST" && find . -type f | sort | xargs sha256sum) > "$MANIFEST"
	echo "manifesto atualizado ($(wc -l < "$MANIFEST") arquivos)"
else
	(cd "$DEST" && sha256sum --quiet -c "$MANIFEST")
	echo "casos de teste do BCF-XML ok ($(wc -l < "$MANIFEST") arquivos)"
fi
