#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Gera um IFC4 grande e sintético (pilares numa grade) para medir desempenho do visualizador.

Uso: gen-large-ifc.py <quantidade-de-pilares> <saida.ifc>
Dados fictícios e determinísticos (mesma entrada, mesmos bytes). Cada pilar tem posição própria e
um conjunto de propriedades, como nos modelos reais. Aprox. 1 KB por pilar: 30 000 pilares ≈ 30 MB.
A saída fica em tests/fixtures/large/ (ignorada pelo git); nunca é commitada.
"""
import hashlib
import sys

CHARS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz_$'


def guid(seed: str) -> str:
    """GUID do IFC (22 caracteres, base 64 própria) derivado de um texto."""
    n = int.from_bytes(hashlib.sha1(seed.encode()).digest()[:16], 'big')
    out = []
    for _ in range(22):
        out.append(CHARS[n % 64])
        n //= 64
    return ''.join(reversed(out))


def main() -> None:
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    count, path = int(sys.argv[1]), sys.argv[2]
    lines = [
        'ISO-10303-21;', 'HEADER;', "FILE_DESCRIPTION(('ViewDefinition [CoordinationView]'),'2;1');",
        "FILE_NAME('grande.ifc','2026-01-01T00:00:00',('Autor Exemplo'),('Organizacao Exemplo'),'bimcde gen-large-ifc','bimcde gen-large-ifc','Nenhuma');",
        "FILE_SCHEMA(('IFC4'));", 'ENDSEC;', 'DATA;',
        f"#1=IFCPROJECT('{guid('project')}',$,'Obra Exemplo',$,$,$,$,(#10),#5);",
        '#2=IFCSIUNIT(*,.LENGTHUNIT.,.MILLI.,.METRE.);', '#3=IFCSIUNIT(*,.AREAUNIT.,$,.SQUARE_METRE.);',
        '#4=IFCSIUNIT(*,.VOLUMEUNIT.,$,.CUBIC_METRE.);', '#5=IFCUNITASSIGNMENT((#2,#3,#4));',
        '#6=IFCCARTESIANPOINT((0.,0.,0.));', '#7=IFCDIRECTION((0.,0.,1.));', '#8=IFCDIRECTION((1.,0.,0.));',
        '#9=IFCAXIS2PLACEMENT3D(#6,#7,#8);',
        "#10=IFCGEOMETRICREPRESENTATIONCONTEXT($,'Model',3,1.E-05,#9,$);",
        "#11=IFCGEOMETRICREPRESENTATIONSUBCONTEXT('Body','Model',*,*,*,*,#10,$,.MODEL_VIEW.,$);",
        f"#12=IFCSITE('{guid('site')}',$,'Terreno Exemplo',$,$,$,$,$,$,$,$,$,$,$);",
        f"#13=IFCBUILDING('{guid('building')}',$,'Edificio Exemplo',$,$,$,$,$,$,$,$,$);",
        f"#14=IFCRELAGGREGATES('{guid('r1')}',$,$,$,#1,(#12));",
        f"#15=IFCRELAGGREGATES('{guid('r2')}',$,$,$,#12,(#13));",
        '#16=IFCCARTESIANPOINT((0.,0.,0.));', '#17=IFCDIRECTION((0.,0.,1.));', '#18=IFCDIRECTION((1.,0.,0.));',
        '#19=IFCAXIS2PLACEMENT3D(#16,#17,#18);', '#20=IFCLOCALPLACEMENT($,#19);',
        f"#21=IFCBUILDINGSTOREY('{guid('storey')}',$,'Pavimento 0',$,$,#20,$,$,$,0.);",
        f"#22=IFCRELAGGREGATES('{guid('r3')}',$,$,$,#13,(#21));",
        '#23=IFCRECTANGLEPROFILEDEF(.AREA.,\'P20x20\',$,0.2,0.2);',
        '#24=IFCCARTESIANPOINT((0.,0.,0.));', '#25=IFCDIRECTION((0.,0.,1.));', '#26=IFCDIRECTION((1.,0.,0.));',
        '#27=IFCAXIS2PLACEMENT3D(#24,#25,#26);', '#28=IFCDIRECTION((0.,0.,1.));',
        '#29=IFCEXTRUDEDAREASOLID(#23,#27,#28,2880.);',
        "#30=IFCSHAPEREPRESENTATION(#11,'Body','SweptSolid',(#29));",
        '#31=IFCPRODUCTDEFINITIONSHAPE($,$,(#30));',
    ]
    nid = 32
    side = int(count ** 0.5) + 1
    columns = []
    for i in range(count):
        x, y = (i % side) * 1000.0, (i // side) * 1000.0
        p, d1, d2, ax, lp, col = nid, nid + 1, nid + 2, nid + 3, nid + 4, nid + 5
        pset, rel, v1, v2, v3 = nid + 6, nid + 7, nid + 8, nid + 9, nid + 10
        lines += [
            f'#{p}=IFCCARTESIANPOINT(({x},{y},0.));', f'#{d1}=IFCDIRECTION((0.,0.,1.));', f'#{d2}=IFCDIRECTION((1.,0.,0.));',
            f'#{ax}=IFCAXIS2PLACEMENT3D(#{p},#{d1},#{d2});', f'#{lp}=IFCLOCALPLACEMENT(#20,#{ax});',
            f"#{col}=IFCCOLUMN('{guid(f'c{i}')}',$,'Pilar {i}',$,$,#{lp},#31,$,$);",
            f"#{pset}=IFCPROPERTYSET('{guid(f'p{i}')}',$,'Pset_ColumnCommon',$,(#{v1},#{v2},#{v3}));",
            f"#{rel}=IFCRELDEFINESBYPROPERTIES('{guid(f'd{i}')}',$,$,$,(#{col}),#{pset});",
            f"#{v1}=IFCPROPERTYSINGLEVALUE('LoadBearing',$,IFCBOOLEAN(.T.),$);",
            f"#{v2}=IFCPROPERTYSINGLEVALUE('Reference',$,IFCIDENTIFIER('PIL-{i:06d}'),$);",
            f"#{v3}=IFCPROPERTYSINGLEVALUE('FireRating',$,IFCLABEL('REI 120'),$);",
        ]
        columns.append(f'#{col}')
        nid += 11
    lines.append(f"#{nid}=IFCRELCONTAINEDINSPATIALSTRUCTURE('{guid('contain')}',$,$,$,({','.join(columns)}),#21);")
    lines += ['ENDSEC;', 'END-ISO-10303-21;']
    with open(path, 'w', encoding='utf-8') as f:
        f.write('\n'.join(lines) + '\n')


if __name__ == '__main__':
    main()
