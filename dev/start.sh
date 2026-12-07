#!/usr/bin/env bash
# Sobe os serviços da instância de desenvolvimento (após reinício do container).
# Uso: dev/start.sh [--only-optional | --no-optional]
set -euo pipefail
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEV_HOME=/opt/bimcde-dev
mkdir -p "$DEV_HOME/bin" "$DEV_HOME/log"

if [[ "${1:-}" != "--only-optional" ]]; then
  pg_ctlcluster 16 main start 2>/dev/null || true
  redis-cli ping >/dev/null 2>&1 || { mkdir -p /var/lib/redis; redis-server --daemonize yes --dir /var/lib/redis; } >/dev/null
  apachectl -k graceful 2>/dev/null || apachectl start
  # No CI não há cron-loop: os testes executam os jobs com `occ background-job:execute`, e um cron em
  # paralelo apagava os jobs do app da fila (ver LESSONS, "cron-loop no CI").
  if [[ "${CI:-0}" != 1 ]] && ! pgrep -f "dev/cron-loop.sh" >/dev/null; then
    nohup "$REPO_DIR/dev/cron-loop.sh" >"$DEV_HOME/log/cron.log" 2>&1 &
  fi
fi

[[ "${1:-}" == "--no-optional" ]] && { echo "[start] serviços iniciados (sem opcionais)"; exit 0; }

# E-mail de teste (opcional): Mailpit em http://localhost:8025 ou, se não puder ser baixado, smtp-sink.py
if ! pgrep -x mailpit >/dev/null; then
  if [[ ! -x "$DEV_HOME/bin/mailpit" ]]; then
    V=$(curl -sfI --max-time 15 https://github.com/axllent/mailpit/releases/latest | grep -i '^location' | sed -E 's#.*/tag/(v[0-9.]+).*#\1#' | tr -d '\r') || true
    if [[ -n "${V:-}" ]]; then
      TMP=$(mktemp -d)
      if curl -sfL -o "$TMP/m.tgz" "https://github.com/axllent/mailpit/releases/download/${V}/mailpit-linux-amd64.tar.gz" \
         && curl -sfL -o "$TMP/sums" "https://github.com/axllent/mailpit/releases/download/${V}/checksums.txt" \
         && (cd "$TMP" && grep 'mailpit-linux-amd64.tar.gz' sums | awk '{print $1"  m.tgz"}' | sha256sum -c >/dev/null); then
        tar xzf "$TMP/m.tgz" -C "$TMP" mailpit && install -m 755 "$TMP/mailpit" "$DEV_HOME/bin/mailpit"
      else
        echo "[start] Aviso: não foi possível baixar/verificar o Mailpit; e-mails de teste não serão capturados." >&2
      fi
      rm -rf "$TMP"
    fi
  fi
  if [[ -x "$DEV_HOME/bin/mailpit" ]]; then
    nohup "$DEV_HOME/bin/mailpit" --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025 >"$DEV_HOME/log/mailpit.log" 2>&1 &
  elif ! pgrep -f "dev/tools/smtp-sink.py" >/dev/null; then
    # Alternativa sem download: receptor SMTP em Python puro; e-mails em /opt/bimcde-dev/mail (ver dev/tools/mail.py)
    nohup python3 "$REPO_DIR/dev/tools/smtp-sink.py" --port 1025 --dir "$DEV_HOME/mail" >"$DEV_HOME/log/smtp-sink.log" 2>&1 &
  fi
fi
echo "[start] serviços iniciados"
