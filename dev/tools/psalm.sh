#!/usr/bin/env bash
# Roda o Psalm. O Psalm 6 exige PHP >= 8.3.16; o PHP do Ubuntu 24.04 se apresenta como 8.3.6
# (com correções de segurança em backport) e é recusado por ele. Nesse caso:
#   - use PSALM_PHP=/caminho/para/php-8.4 se tiver outro PHP disponível; ou
#   - localmente a análise é pulada com aviso (exit 0), e o CI (lint.yml, setup-php) é a referência;
#   - com CI=1 o pulo vira erro.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/../.."
PHP_BIN="${PSALM_PHP:-php}"
if "$PHP_BIN" -r 'exit(PHP_VERSION_ID >= 80316 ? 0 : 1);'; then
	exec "$PHP_BIN" vendor/bin/psalm --no-cache --threads=1 "$@"
fi
msg="psalm: PHP $("$PHP_BIN" -r 'echo PHP_VERSION;') < 8.3.16; análise pulada (defina PSALM_PHP ou confie no CI)."
if [[ "${CI:-}" == "1" || "${CI:-}" == "true" ]]; then echo "$msg" >&2; exit 1; fi
echo "AVISO: $msg" >&2
