#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Exige cobertura mínima de linhas (relatório clover do PHPUnit) nas classes críticas.

Uso: coverage-check.py <clover.xml> [mínimo=90]

As classes exigidas ficam em REQUIRED: código de autorização e de permissão (AGENTS.md §0.4),
que precisa de cobertura alta. Classes novas desse tipo entram aqui na etapa que as cria.
"""
import sys
import xml.etree.ElementTree as ET

REQUIRED = [
    'lib/Service/PathRuleResolver.php',
    'lib/Service/ProjectAccessService.php',
    # AuditService fala com o banco (transação e trava da ponta): só se testa no servidor (AuditChainTest, LESSONS [5.10]).
    'lib/Audit/AuditHasher.php',
    'lib/Model/Permission.php',
    'lib/Model/Role.php',
    'lib/Bcf/Import/BcfPackage.php',
]


def main() -> int:
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    minimum = float(sys.argv[2]) if len(sys.argv) > 2 else 90.0
    root = ET.parse(sys.argv[1]).getroot()
    found = {}
    for f in root.iter('file'):
        name = f.get('name', '').replace('\\', '/')
        m = f.find('metrics')
        if m is None:
            continue
        for req in REQUIRED:
            if name.endswith('/' + req):
                total = int(m.get('statements', 0))
                covered = int(m.get('coveredstatements', 0))
                found[req] = (covered, total)
    fail = False
    for req in REQUIRED:
        if req not in found:
            print(f'FALTA  {req}: ausente do relatório')
            fail = True
            continue
        covered, total = found[req]
        pct = 100.0 if total == 0 else 100.0 * covered / total
        ok = pct >= minimum
        fail |= not ok
        print(f'{"ok   " if ok else "BAIXA"}  {pct:6.2f}%  ({covered}/{total})  {req}')
    print(f'mínimo: {minimum:.0f}%')
    return 1 if fail else 0


if __name__ == '__main__':
    sys.exit(main())
