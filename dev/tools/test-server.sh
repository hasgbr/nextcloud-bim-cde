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
# Testes que também falam WebDAV com a instância precisam das senhas do seed (variáveis de
# ambiente, como na suíte de integração). O runuser -u preserva o ambiente.
CRED_FILE="${CRED_FILE:-$HOME/.nc-dev-credentials}"
if [[ -r "$CRED_FILE" ]]; then
	set -a
	# shellcheck disable=SC1090
	source "$CRED_FILE"
	set +a
fi
exec runuser -u www-data -- "${cmd[@]}"
