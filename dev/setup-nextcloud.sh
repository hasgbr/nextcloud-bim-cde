#!/usr/bin/env bash
# =============================================================================
# Instala uma instância Nextcloud de DESENVOLVIMENTO nesta máquina (Ubuntu 24.04),
# de forma nativa (sem Docker), e liga o app deste repositório via symlink.
#
# Idempotente: pode ser executado várias vezes. Requer root.
#
# Variáveis opcionais:
#   NC_VERSION   (padrão 35.0.3; aceita pré-lançamentos, ex.: 35.0.4rc2)
#   NC_PORT      (padrão 8080)
#   CI=1         pula componentes opcionais (Mailpit, cliente de sync)
#
# Credenciais geradas ficam em $CRED_FILE (fora do git, chmod 600).
# NUNCA use esta instância ou estas credenciais em produção.
# =============================================================================
set -euo pipefail

NC_VERSION="${NC_VERSION:-35.0.3}"
NC_PORT="${NC_PORT:-8080}"
NC_DIR=/var/www/nextcloud
NC_DATA=/var/www/nc-data
CACHE_DIR=/var/cache/bimcde-dev
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CRED_FILE="${CRED_FILE:-$HOME/.nc-dev-credentials}"
APP_ID=bimcde

log() { printf '\n\033[1;34m[setup]\033[0m %s\n' "$*"; }
occ() { runuser -u www-data -- php "$NC_DIR/occ" "$@"; }

[[ $EUID -eq 0 ]] || { echo "Execute como root." >&2; exit 1; }

# --- 1. Pacotes ---------------------------------------------------------------
log "Instalando pacotes"
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
PKGS=(apache2 libapache2-mod-php8.3 php8.3-gmp php8.3-bcmath php8.3-apcu
      php8.3-pgsql php8.3-intl php8.3-zip php8.3-gd php8.3-curl php8.3-mbstring php8.3-xml
      postgresql-16 redis-server bzip2 jq gnupg openssl curl)
# Opcionais: imagick (prévias) e cliente de sync. No CI ficam de fora, porque o runner usa o PPA
# do PHP e o metapacote php-imagick puxaria outra versão do PHP.
[[ "${CI:-0}" == 1 ]] || PKGS+=(php-imagick nextcloud-desktop-cmd)
apt-get install -y -qq "${PKGS[@]}" >/dev/null

# --- 2. Serviços (sem systemd) -----------------------------------------------
log "Iniciando PostgreSQL e Redis"
[[ -d /etc/postgresql/16/main ]] || pg_createcluster 16 main >/dev/null
pg_ctlcluster 16 main start 2>/dev/null || true
pg_isready -q || { sleep 3; pg_isready; }
if ! redis-cli ping >/dev/null 2>&1; then { mkdir -p /var/lib/redis; redis-server --daemonize yes --dir /var/lib/redis; } >/dev/null; fi

# --- 3. Credenciais ------------------------------------------------------------
if [[ ! -f "$CRED_FILE" ]]; then
  log "Gerando credenciais de desenvolvimento em $CRED_FILE"
  umask 077
  cat >"$CRED_FILE" <<EOF
# Credenciais da instância Nextcloud de DESENVOLVIMENTO (não versionar)
NC_URL=http://localhost:${NC_PORT}
DB_PASS=$(openssl rand -hex 16)
ADMIN_USER=admin
ADMIN_PASS=$(openssl rand -hex 12)
DEV_USER_PASS=$(openssl rand -hex 10)
EOF
fi
# shellcheck disable=SC1090
source "$CRED_FILE"

# --- 4. Banco ------------------------------------------------------------------
log "Preparando banco PostgreSQL"
if ! runuser -u postgres -- psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='nextcloud'" | grep -q 1; then
  runuser -u postgres -- psql -q -c "CREATE USER nextcloud WITH PASSWORD '${DB_PASS}' CREATEDB;"
fi
if ! runuser -u postgres -- psql -tAc "SELECT 1 FROM pg_database WHERE datname='nextcloud'" | grep -q 1; then
  runuser -u postgres -- psql -q -c "CREATE DATABASE nextcloud OWNER nextcloud TEMPLATE template0 ENCODING 'UTF8';"
fi

# --- 5. Download e verificação -----------------------------------------------
mkdir -p "$CACHE_DIR"
TARBALL="$CACHE_DIR/nextcloud-${NC_VERSION}.tar.bz2"
# versões de pré-lançamento (35.0.4rc2, 36.0.0beta1…) ficam em /prereleases/ (etapa 7.3: compatibilidade)
if [[ "$NC_VERSION" =~ (rc|beta|alpha)[0-9]*$ ]]; then NC_DL="https://download.nextcloud.com/server/prereleases"; else NC_DL="https://download.nextcloud.com/server/releases"; fi
if [[ ! -f "$NC_DIR/version.php" ]] || ! grep -q "'${NC_VERSION}'" "$NC_DIR/version.php"; then
  if [[ ! -f "$TARBALL" ]]; then
    log "Baixando Nextcloud ${NC_VERSION}"
    curl -sfL -o "$TARBALL.part" "$NC_DL/nextcloud-${NC_VERSION}.tar.bz2"
    mv "$TARBALL.part" "$TARBALL"
  fi
  log "Verificando SHA-256"
  curl -sfL -o "$TARBALL.sha256" "$NC_DL/nextcloud-${NC_VERSION}.tar.bz2.sha256"
  (cd "$CACHE_DIR" && sha256sum --ignore-missing -c "$(basename "$TARBALL").sha256" | grep -q ": OK")
  log "Extraindo em $NC_DIR"
  rm -rf "$NC_DIR"
  tar xjf "$TARBALL" -C /var/www
fi
mkdir -p "$NC_DIR/custom_apps" "$NC_DATA"
chown -R www-data:www-data "$NC_DIR" "$NC_DATA"

# apps_paths em arquivo próprio: definir chave a chave via occ deixa a config
# inválida no meio do caminho (o NC perde a pasta de apps). Ver LESSONS [0.2].
if [[ -f "$NC_DIR/config/config.php" ]] && grep -q "'apps_paths'" "$NC_DIR/config/config.php"; then
  php -r '$f=$argv[1]; require $f; unset($CONFIG["apps_paths"]);
    file_put_contents($f, "<?php\n\$CONFIG = ".var_export($CONFIG, true).";\n");' "$NC_DIR/config/config.php"
fi
cat >"$NC_DIR/config/apps.config.php" <<EOF
<?php
\$CONFIG = [
  'apps_paths' => [
    ['path' => '${NC_DIR}/apps', 'url' => '/apps', 'writable' => false],
    ['path' => '${NC_DIR}/custom_apps', 'url' => '/custom_apps', 'writable' => true],
  ],
];
EOF
chown -R www-data:www-data "$NC_DIR/config"

# --- 6. Instalação -----------------------------------------------------------
if ! grep -q "'installed' => true" "$NC_DIR/config/config.php" 2>/dev/null; then
  log "Instalando Nextcloud"
  occ maintenance:install --database pgsql --database-host localhost --database-name nextcloud \
    --database-user nextcloud --database-pass "$DB_PASS" \
    --admin-user "$ADMIN_USER" --admin-pass "$ADMIN_PASS" --data-dir "$NC_DATA"
fi

log "Configurando"
occ config:system:set trusted_domains 0 --value=localhost >/dev/null
occ config:system:set trusted_domains 1 --value=127.0.0.1 >/dev/null
occ config:system:set trusted_domains 2 --value="localhost:${NC_PORT}" >/dev/null
occ config:system:set overwrite.cli.url --value="http://localhost:${NC_PORT}" >/dev/null
occ config:system:set debug --value=true --type=boolean >/dev/null
# no CI o log em nível debug custa ~15% do tempo da suíte (milhares de requisições e operações de
# arquivo); lá basta warning. No dev local continua em debug.
occ config:system:set loglevel --value="$([[ "${CI:-0}" == 1 ]] && echo 2 || echo 0)" --type=integer >/dev/null
occ config:system:set memcache.local --value='\OC\Memcache\APCu' >/dev/null
occ config:system:set memcache.locking --value='\OC\Memcache\Redis' >/dev/null
occ config:system:set redis host --value=localhost >/dev/null
occ config:system:set redis port --value=6379 --type=integer >/dev/null
occ config:system:set mail_smtpmode --value=smtp >/dev/null
occ config:system:set mail_smtphost --value=127.0.0.1 >/dev/null
occ config:system:set mail_smtpport --value=1025 --type=integer >/dev/null
occ config:system:set mail_from_address --value=nextcloud >/dev/null
occ config:system:set mail_domain --value=example.test >/dev/null
occ config:system:set default_phone_region --value=BR >/dev/null
occ config:system:set maintenance_window_start --value=1 --type=integer >/dev/null
occ background:cron >/dev/null
# o assistente de primeiro acesso cobre a tela e quebra os testes e2e (LESSONS [0.9])
occ app:disable firstrunwizard >/dev/null 2>&1 || true
# Ajustes recomendados pelos setup checks (idempotentes)
occ db:add-missing-indices >/dev/null
occ maintenance:repair --include-expensive >/dev/null

# --- 7. PHP e Apache ---------------------------------------------------------
log "Configurando PHP e Apache"
cat >/etc/php/8.3/apache2/conf.d/90-nextcloud-dev.ini <<'EOF'
memory_limit = 1G
upload_max_filesize = 2G
post_max_size = 2G
max_execution_time = 3600
output_buffering = 0
apc.enable_cli = 1
opcache.interned_strings_buffer = 32
opcache.revalidate_freq = 0
EOF
cp /etc/php/8.3/apache2/conf.d/90-nextcloud-dev.ini /etc/php/8.3/cli/conf.d/90-nextcloud-dev.ini

cat >/etc/apache2/sites-available/nextcloud-dev.conf <<EOF
Listen ${NC_PORT}
<VirtualHost *:${NC_PORT}>
  DocumentRoot ${NC_DIR}
  <Directory ${NC_DIR}/>
    Require all granted
    AllowOverride All
    Options FollowSymLinks MultiViews
  </Directory>
  ErrorLog \${APACHE_LOG_DIR}/nextcloud-dev-error.log
  CustomLog \${APACHE_LOG_DIR}/nextcloud-dev-access.log combined
</VirtualHost>
EOF
# Não ouvir na porta 80
sed -i 's/^Listen 80$/# Listen 80 (desativado para o ambiente de dev)/' /etc/apache2/ports.conf
a2dissite -q 000-default >/dev/null 2>&1 || true
a2ensite -q nextcloud-dev >/dev/null
# mod_php exige o MPM prefork (o runner do CI vem com o event ativo)
a2dismod -q mpm_event mpm_worker >/dev/null 2>&1 || true
a2enmod -q mpm_prefork rewrite headers env dir mime php8.3 >/dev/null
apachectl -k graceful 2>/dev/null || apachectl start
occ maintenance:update:htaccess >/dev/null || true

# --- 8. App em desenvolvimento -----------------------------------------------
log "Ligando o app ${APP_ID} via symlink"
# o www-data precisa atravessar todos os diretórios até o repositório (no CI: /home/runner/work/…)
d="$REPO_DIR"; while [[ "$d" != / ]]; do chmod o+x "$d"; d=$(dirname "$d"); done
chmod o+rx "$REPO_DIR"
ln -sfn "$REPO_DIR" "$NC_DIR/custom_apps/${APP_ID}"

# --- 9. Componentes opcionais ------------------------------------------------
if [[ "${CI:-0}" != 1 ]]; then
  "$REPO_DIR/dev/start.sh" || true
else
  "$REPO_DIR/dev/start.sh" --no-optional || true
fi

log "Pronto: http://localhost:${NC_PORT}  (credenciais em $CRED_FILE)"
STATUS_JSON=$(curl -s "http://localhost:${NC_PORT}/status.php" || true)
if jq -e '.installed == true' >/dev/null 2>&1 <<<"$STATUS_JSON"; then
  jq -c '{installed,versionstring,maintenance}' <<<"$STATUS_JSON"
else
  echo "ERRO: status.php não respondeu como esperado:" >&2
  head -c 500 <<<"$STATUS_JSON" >&2; echo >&2
  exit 1
fi
