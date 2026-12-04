#!/usr/bin/env bash
# Acompanha o log do Nextcloud de forma legível. Uso: dev/logs.sh [filtro-de-app]
LOG=/var/www/nc-data/nextcloud.log
if [[ -n "${1:-}" ]]; then
  tail -F "$LOG" | jq -c --arg app "$1" 'select(.app==$app) | {time,level,app,message}'
else
  tail -F "$LOG" | jq -c '{time,level,app,message}'
fi
