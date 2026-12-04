#!/usr/bin/env bash
# Falha se o código do app usar API privada do Nextcloud (OC\…) fora de lib/Storage/.
# Motivo: API privada muda sem aviso entre versões; fica isolada e coberta pela matriz de testes
# da máscara (ver docs/research/nc35-storage-wrappers.md e LESSONS §L-6).
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
hits=$(grep -rnE '(^use OC\\|[^A-Za-z_]\\OC\\|[^A-Za-z_]\\OC::|[^A-Za-z_]OC_[A-Z][A-Za-z]+::)' lib --include='*.php' | grep -v '^lib/Storage/' || true)
if [[ -n "$hits" ]]; then
	echo "API privada do Nextcloud fora de lib/Storage/:" >&2
	echo "$hits" >&2
	exit 1
fi
echo "check-private-api: ok"
