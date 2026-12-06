# Origem e licença das fixtures

Todas as fixtures abaixo são **originais deste projeto**, com dados fictícios, geradas de forma determinística por
[`dev/tools/gen-fixtures.py`](../../dev/tools/gen-fixtures.py) (rodar de novo produz bytes idênticos).
Licença: **CC0-1.0** (domínio público). Nenhum arquivo de terceiros.

| Arquivo | Conteúdo | Esquema | Uso nos testes |
|---|---|---|---|
| `ifc/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc` | 2 pavimentos, 8 paredes, 2 lajes, `Pset_WallCommon` | IFC4 | viewer, federação, propriedades, BCF 3D |
| `ifc/OBR1-EST-ZZ-ZZ-M3-S-0001.ifc` | 10 pilares 20×20 (perfil extrudado), `Pset_ColumnCommon` | IFC4 | federação, seleção por GlobalId |
| `ifc/OBR1-ELE-ZZ-ZZ-M3-E-0001.ifc` | 8 luminárias + 2 quadros (malhas) | IFC4 | federação, visibilidade/cores |
| `ifc/schema-ifc2x3.ifc` | modelo ARQ com OwnerHistory | IFC2X3 | parser de cabeçalho (5.7), compatibilidade do viewer |
| `ifc/schema-ifc4x3.ifc` | modelo ARQ | IFC4X3_ADD2 | parser de cabeçalho (5.7) |
| `pdf/OBR1-ARQ-ZZ-00-DR-A-0001.pdf` | prancha A3 com 2 folhas (planta e corte) e carimbo; textos pesquisáveis "OBRA EXEMPLO", "PLANTA BAIXA - PAVIMENTO TERREO", "CORTE AA" | PDF 1.4 | viewer PDF, busca, marcações 2D |
| `pdf/OBR1-ARQ-ZZ-00-DR-A-0001-rev2.pdf` | a mesma prancha, 2ª revisão: parede divisória deslocada e "SALA 03" nova | PDF 1.4 | comparação de revisões do viewer PDF |
| `img/OBR1-ARQ-ZZ-00-DR-A-0003.png` | planta esquemática 800×500 | PNG | modo imagem do viewer |

Validação (registrada em `docs/test-reports/0.3.md`): `ifcopenshell.validate` sem erros nos 5 IFCs e geometria
processável (`ifcopenshell.geom`) em 100% dos produtos.

Ferramentas usadas só para gerar (não são dependências do app): IfcOpenShell (LGPL-3.0), ReportLab (BSD), Pillow (HPND).
