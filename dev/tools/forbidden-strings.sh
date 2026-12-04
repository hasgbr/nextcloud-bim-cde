#!/usr/bin/env bash
# Verifica se o conteúdo adicionado (staged) contém termos proibidos.
# A lista fica FORA do repositório: ${BIMCDE_FORBIDDEN_FILE:-~/.config/bimcde/forbidden.txt}
# Uso: dev/tools/forbidden-strings.sh [--all]   (--all verifica todos os arquivos versionados)
set -euo pipefail
LIST="${BIMCDE_FORBIDDEN_FILE:-$HOME/.config/bimcde/forbidden.txt}"
if [[ ! -f "$LIST" ]]; then
  echo "[forbidden-strings] AVISO: lista $LIST não encontrada; verificação de termos proibidos ignorada." >&2
  exit 0
fi
mapfile -t TERMS < <(grep -vE '^\s*(#|$)' "$LIST")
[[ ${#TERMS[@]} -eq 0 ]] && exit 0
if [[ "${1:-}" == "--all" ]]; then
  CONTENT_CMD=(git grep -I -n -i -F)
  FOUND=0
  for t in "${TERMS[@]}"; do
    if "${CONTENT_CMD[@]}" -e "$t" -- . >/dev/null 2>&1; then
      echo "[forbidden-strings] termo proibido encontrado nos arquivos versionados (termo nº oculto)." >&2
      "${CONTENT_CMD[@]}" -l -e "$t" -- . >&2 || true
      FOUND=1
    fi
  done
  exit $FOUND
fi
DIFF=$(git diff --cached -U0 --no-color | grep -E '^\+' | grep -vE '^\+\+\+ ' || true)
NAMES=$(git diff --cached --name-only)
FOUND=0
for t in "${TERMS[@]}"; do
  if grep -qiF -- "$t" <<<"$DIFF$NAMES"; then
    echo "[forbidden-strings] BLOQUEADO: o commit contém um termo da lista privada de termos proibidos." >&2
    FOUND=1
  fi
done
exit $FOUND
