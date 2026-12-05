#!/usr/bin/env bash
# Roda a suíte "server" (tests/Server, Nextcloud carregado) como o usuário do servidor web.
# Uso: dev/tools/test-server.sh [args do phpunit]   (como root ou www-data)
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
cmd=(php vendor/bin/phpunit -c tests/phpunit.server.xml "$@")
if [[ "$(id -un)" == www-data ]]; then
	exec "${cmd[@]}"
fi
[[ $EUID -eq 0 ]] || { echo "Execute como root (ou www-data)." >&2; exit 1; }
exec runuser -u www-data -- "${cmd[@]}"
