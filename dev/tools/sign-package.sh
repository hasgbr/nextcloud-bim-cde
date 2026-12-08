#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Assina o pacote instalável (etapa 7.5): descompacta o .tar.gz gerado por `make appstore`, grava
# appinfo/signature.json com `occ integrity:sign-app` e recompacta, gerando o novo .sha256.
#
#   dev/tools/sign-package.sh <pacote.tar.gz> <chave-privada.key> <certificado.crt> [<saída.tar.gz>]
#
# RODE NA SUA MÁQUINA (ou no servidor de confiança). A chave privada nunca deve ser enviada ao
# repositório, ao CI nem a uma sessão de agente. O comando precisa de um Nextcloud 35 com `occ`
# (variável OCC, padrão `occ` no PATH; ex.: OCC="sudo -u www-data php /var/www/nextcloud/occ").
# Se o occ roda como outro usuário (ex.: www-data), defina OCC_AS_OTHER_USER=1: a pasta de trabalho temporária
# (só o pacote público, nunca a chave) fica gravável por todos durante a assinatura.
# Qualquer mudança no conteúdo depois de assinar exige assinar de novo.
set -euo pipefail

PKG="${1:?uso: $0 <pacote.tar.gz> <chave.key> <certificado.crt> [<saída.tar.gz>]}"
KEY="${2:?faltou a chave privada}"
CRT="${3:?faltou o certificado}"
OUT="${4:-}"
OCC="${OCC:-occ}"
APP_ID="bimcde"

[[ -f "$PKG" && -f "$KEY" && -f "$CRT" ]] || { echo "Arquivo não encontrado (pacote, chave ou certificado)." >&2; exit 1; }
[[ -n "$OUT" ]] || OUT="${PKG%.tar.gz}-signed.tar.gz"
# caminhos absolutos: o occ pode rodar como outro usuário e em outra pasta
PKG="$(realpath "$PKG")"; KEY="$(realpath "$KEY")"; CRT="$(realpath "$CRT")"; OUT="$(realpath -m "$OUT")"

# o certificado precisa ser do app: o CN é o identificador (regra do código de assinatura do Nextcloud)
CN="$(openssl x509 -in "$CRT" -noout -subject -nameopt multiline | sed -n 's/^ *commonName *= *//p' | head -1)"
[[ "$CN" == "$APP_ID" ]] || { echo "O CN do certificado é '$CN'; precisa ser '$APP_ID'." >&2; exit 1; }
# a chave precisa casar com o certificado
[[ "$(openssl x509 -in "$CRT" -noout -pubkey | sha256sum)" == "$(openssl pkey -in "$KEY" -pubout | sha256sum)" ]] \
	|| { echo "A chave privada não corresponde ao certificado." >&2; exit 1; }

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
tar -xzf "$PKG" -C "$WORK"
[[ -d "$WORK/$APP_ID/appinfo" ]] || { echo "O pacote não tem a pasta '$APP_ID/appinfo'." >&2; exit 1; }
rm -f "$WORK/$APP_ID/appinfo/signature.json"
[[ "${OCC_AS_OTHER_USER:-}" == "1" ]] && chmod -R a+rwX "$WORK" && chmod 755 "$WORK"

# shellcheck disable=SC2086
$OCC integrity:sign-app --privateKey="$KEY" --certificate="$CRT" --path="$WORK/$APP_ID"
[[ -s "$WORK/$APP_ID/appinfo/signature.json" ]] || { echo "A assinatura não foi gravada." >&2; exit 1; }

tar -C "$WORK" -czf "$OUT" "$APP_ID"
( cd "$(dirname "$OUT")" && sha256sum "$(basename "$OUT")" > "$(basename "$OUT").sha256" )
echo "Pacote assinado: $OUT"
echo "SHA-256:         $(cut -d' ' -f1 "$OUT.sha256")"
