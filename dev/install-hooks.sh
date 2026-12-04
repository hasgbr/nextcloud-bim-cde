#!/usr/bin/env bash
# Ativa os hooks versionados em dev/hooks para este clone.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
git config core.hooksPath dev/hooks
chmod +x dev/hooks/* dev/tools/*.sh
echo "Hooks ativados (core.hooksPath=dev/hooks)."
[[ -f "$HOME/.config/bimcde/forbidden.txt" ]] || echo "Lembrete: crie ~/.config/bimcde/forbidden.txt com os termos proibidos (fora do repositório)."
