#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Compara pares de árvores de diretórios por lista de arquivos e sha256 (ADR-004).

Uso: dev/tools/compare-trees.py ORIGEM DESTINO [ORIGEM DESTINO ...]

Serve para conferir, sem depender do app, que `occ bimcde:project:migrate-legacy` copiou tudo:
rode como o usuário do servidor web sobre o diretório de dados do Nextcloud, por exemplo
`<datadir>/cde/files/Obras/Obra Legada/ELE` e `<datadir>/cde/files/CDE/OBR1/Obra/01_COMPARTILHADO/ELE`.

Saída 0 se cada par tiver os mesmos arquivos com o mesmo conteúdo; 1 se houver diferença; 2 em
erro de uso. Pastas vazias não contam (a migração copia arquivos).
"""
from __future__ import annotations

import hashlib
import os
import sys


def tree(root: str) -> dict[str, tuple[int, str]]:
    out: dict[str, tuple[int, str]] = {}
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames.sort()
        for name in sorted(filenames):
            full = os.path.join(dirpath, name)
            h = hashlib.sha256()
            with open(full, 'rb') as f:
                for chunk in iter(lambda: f.read(1 << 20), b''):
                    h.update(chunk)
            out[os.path.relpath(full, root)] = (os.path.getsize(full), h.hexdigest())
    return out


def compare(src: str, dst: str) -> list[str]:
    for d in (src, dst):
        if not os.path.isdir(d):
            return [f'não é diretório: {d}']
    a, b = tree(src), tree(dst)
    problems = [f'faltando no destino: {p}' for p in sorted(a.keys() - b.keys())]
    problems += [f'sobrando no destino: {p}' for p in sorted(b.keys() - a.keys())]
    problems += [f'conteúdo diferente: {p}' for p in sorted(a.keys() & b.keys()) if a[p] != b[p]]
    print(f'{src} → {dst}: {len(a)} arquivo(s) na origem, {len(b)} no destino, {len(problems)} diferença(s)')
    return problems


def main(argv: list[str]) -> int:
    if len(argv) < 2 or len(argv) % 2:
        print(__doc__.strip().splitlines()[2], file=sys.stderr)
        return 2
    bad = 0
    for i in range(0, len(argv), 2):
        for p in compare(argv[i], argv[i + 1]):
            print('  ' + p)
            bad += 1
    return 1 if bad else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
