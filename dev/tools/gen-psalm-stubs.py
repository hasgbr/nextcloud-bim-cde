#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Gera tests/stubs/oc-private.php: assinaturas (sem corpo) das classes privadas do Nextcloud que
lib/Storage/ estende (ADR-001), para o Psalm, que só conhece o nextcloud/ocp.

Uso: dev/tools/gen-psalm-stubs.py [/var/www/nextcloud] > tests/stubs/oc-private.php
Regerar a cada versão major do Nextcloud e conferir o diff.
"""
import re
import sys

ROOT = sys.argv[1] if len(sys.argv) > 1 else '/var/www/nextcloud'
CLASSES = [
    # arquivo, namespace, declaração substituta (sem interfaces/classes privadas)
    ('lib/private/Files/Storage/Wrapper/Wrapper.php', 'OC\\Files\\Storage\\Wrapper',
     'class Wrapper implements \\OCP\\Files\\Storage\\IStorage, \\OCP\\Files\\Storage\\ILockingStorage, \\OCP\\Files\\Storage\\IWriteStreamStorage'),
    ('lib/private/Files/Cache/Wrapper/CacheWrapper.php', 'OC\\Files\\Cache\\Wrapper',
     'class CacheWrapper implements \\OCP\\Files\\Cache\\ICache'),
]

# tipos privados nas assinaturas → equivalentes públicos
REPLACE = [
    ('): Storage {', '): IStorage {'),
    ('?CacheDependencies $dependencies', 'mixed $dependencies'),
]

# classe-mãe privada: os métodos públicos dela que a classe não redefine entram no stub
PARENT = {
    'OC\\Files\\Cache\\Wrapper': 'lib/private/Files/Cache/Cache.php',
}


def method_name(line: str) -> str | None:
    m = re.search(r'function\s+(\w+)', line)
    return m.group(1) if m else None


def strip_bodies(src: str) -> list[str]:
    """Devolve as declarações de propriedades e métodos, com `{}` no lugar dos corpos."""
    body = src[src.index('{', src.index('\nclass ')) + 1: src.rindex('}')]
    out, i, n = [], 0, len(body)
    while i < n:
        m = re.compile(r'\n\t(?:#\[[^\n]*\]\n\t)*((?:public|protected|private)[^\n;{]*?(?:function[^{;]*|[^\n]*;))').search(body, i)
        if not m:
            break
        decl = m.group(1).rstrip()
        if 'private' in decl.split('function')[0]:
            pass
        j = m.end()
        if 'function' in decl and not decl.endswith(';'):
            # pula o corpo com contagem de chaves
            k = body.index('{', j)
            depth = 0
            while True:
                if body[k] == '{':
                    depth += 1
                elif body[k] == '}':
                    depth -= 1
                    if depth == 0:
                        break
                k += 1
            if not decl.startswith('private'):
                out.append('\t' + decl.strip() + ' {}')
            i = k + 1
        else:
            if not decl.startswith('private'):
                out.append('\t' + re.sub(r'\s*=\s*[^;]*;', ';', decl.strip()))
            i = j
    return out


print('<?php\n\n// SPDX-FileCopyrightText: Nextcloud GmbH and Nextcloud contributors')
print('// SPDX-License-Identifier: AGPL-3.0-or-later')
print('// Gerado por dev/tools/gen-psalm-stubs.py a partir do Nextcloud; só para o Psalm.\n')
for path, ns, decl in CLASSES:
    src = open(f'{ROOT}/{path}', encoding='utf-8').read()
    uses = [u for u in re.findall(r'^use ([^;]+);', src, re.M) if not u.startswith('OC\\') and u != 'Override']
    print(f'namespace {ns} {{')
    for u in uses:
        print(f'\tuse {u};')
    print(f'\t{decl} {{')
    lines = strip_bodies(src)
    if ns in PARENT:
        have = {method_name(x) for x in lines}
        psrc = open(f'{ROOT}/{PARENT[ns]}', encoding='utf-8').read()
        for x in strip_bodies(psrc):
            name = method_name(x)
            if name and name not in have and x.strip().startswith('public') and 'static' not in x:
                lines.append(x)
        uses += [u for u in re.findall(r'^use ([^;]+);', psrc, re.M) if not u.startswith('OC\\') and u != 'Override' and u not in uses]
    for line in lines:
        for a, b in REPLACE:
            line = line.replace(a, b)
        print('\t' + line)
    print('\t}\n}\n')
