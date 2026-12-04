#!/usr/bin/env bash
# APAGA a instância de desenvolvimento (banco + dados) e reinstala. Uso: dev/reset.sh --yes
set -euo pipefail
[[ "${1:-}" == "--yes" ]] || { echo "Isto apaga TODOS os dados da instância de dev. Rode com --yes." >&2; exit 1; }
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
runuser -u postgres -- psql -q -c "DROP DATABASE IF EXISTS nextcloud;"
rm -rf /var/www/nc-data
rm -f /var/www/nextcloud/config/config.php
"$REPO_DIR/dev/setup-nextcloud.sh"
