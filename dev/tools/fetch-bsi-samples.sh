#!/usr/bin/env bash
# Baixa os IFCs de exemplo da buildingSMART (repositório Sample-Test-Files, licença CC BY 4.0) para
# tests/fixtures/large/buildingsmart/<esquema>/<conjunto>/<arquivo>.ifc e confere o sha256 de cada um contra
# tests/fixtures/buildingsmart.sha256. Não são versionados aqui (o diretório é ignorado pelo git): o commit
# abaixo trava o conteúdo e o manifesto é a segunda trava. Atribuição em tests/fixtures/SOURCES.md.
# Uso: dev/tools/fetch-bsi-samples.sh [--update-manifest]
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
DEST="$ROOT/tests/fixtures/large/buildingsmart"
MANIFEST="$ROOT/tests/fixtures/buildingsmart.sha256"
REPO=https://github.com/buildingSMART/Sample-Test-Files.git
SHA=5030f652e85d3e679b392fcb38bfa3328d6d9f79
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
git init -q "$TMP/repo"
git -C "$TMP/repo" remote add origin "$REPO"
git -C "$TMP/repo" fetch -q --depth 1 origin "$SHA"
git -C "$TMP/repo" checkout -q FETCH_HEAD
rm -rf "$DEST"
mkdir -p "$DEST"
cd "$TMP/repo"
# "IFC 4.0.2.1 (IFC 4 ADD2 TC1)/Simple-Scene/Building-Architecture.ifc" -> ifc4/simple-scene/Building-Architecture.ifc
find . -name '*.ifc' -not -path './.git/*' -print0 | while IFS= read -r -d '' f; do
	rel="${f#./}"
	dir="$(dirname "$rel")"
	case "$dir" in
		"IFC 2.3.0.1"*) schema=ifc2x3 ;;
		"IFC 4.0.2.1"*) schema=ifc4 ;;
		"IFC 4.3.2.0"*) schema=ifc4x3 ;;
		*) continue ;;
	esac
	case "$(basename "$dir")" in
		Simple-Scene) set=simple-scene ;;
		ISO*) set=iso-referenceview ;;
		*) continue ;;
	esac
	mkdir -p "$DEST/$schema/$set"
	cp "$f" "$DEST/$schema/$set/$(basename "$rel")"
done
if [ "${1:-}" = "--update-manifest" ]; then
	(cd "$DEST" && find . -type f | sort | xargs sha256sum) > "$MANIFEST"
	echo "manifesto atualizado ($(wc -l < "$MANIFEST") arquivos)"
else
	(cd "$DEST" && sha256sum --quiet -c "$MANIFEST")
	echo "IFCs da buildingSMART ok ($(wc -l < "$MANIFEST") arquivos) em $DEST"
fi
