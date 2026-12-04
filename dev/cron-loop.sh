#!/usr/bin/env bash
# Executa o cron do Nextcloud a cada 5 minutos (substitui o cron do sistema no container).
while true; do
  runuser -u www-data -- php -f /var/www/nextcloud/cron.php || echo "[cron] falhou em $(date -Is)"
  sleep "${CRON_INTERVAL:-300}"
done
