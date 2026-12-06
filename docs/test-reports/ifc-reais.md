# Relatório — IFCs reais da buildingSMART no visualizador

- **Data:** 2026-12-06 · **NC:** 35.0.3 (instância de dev) · **App:** 0.4.0 · **Navegador:** Chromium headless, renderização por software
- **Origem dos arquivos:** [buildingSMART/Sample-Test-Files](https://github.com/buildingSMART/Sample-Test-Files), commit `5030f652e85d3e679b392fcb38bfa3328d6d9f79`, licença **CC BY 4.0** (atribuição em `tests/fixtures/SOURCES.md`). Os arquivos **não** estão no repositório: `dev/tools/fetch-bsi-samples.sh` os baixa para `tests/fixtures/large/buildingsmart/` (ignorado pelo git) e confere o sha256 de cada um contra `tests/fixtures/buildingsmart.sha256`.
- **Por que:** até aqui só havia fixtures sintéticas geradas pelo projeto (`gen-fixtures.py`). Estes arquivos vêm de outras ferramentas e exercitam o `web-ifc` com geometria que nós não escrevemos.

## O que foi testado
`tests/e2e/viewer-bsi.spec.ts` (pulado sozinho se os arquivos não foram baixados):

1. **Carga individual de cada um dos 35 IFCs** (IFC2X3, IFC4 e IFC4X3_ADD2; cenas `Simple-Scene` de edificação e infraestrutura mais 5 arquivos `ReferenceView` do ISO): upload ao WIP pelo WebDAV, abertura no visualizador, conversão no navegador, canvas deixa de ser a cena vazia, cache de fragments gravado, 2ª abertura servida do cache, **nenhum erro de console nem de CSP**.
2. **Federação** de `Building-Architecture`, `Building-Structural` e `Building-Hvac` (IFC4): os três modelos carregam juntos e aparecem na árvore.
3. **Ponto de vista 3D**: vista de topo, seleção de um elemento (GlobalId de 22 caracteres), apontamento criado a partir da vista; o servidor guarda a seleção por `ifc_guid`; abrir o link do apontamento em página nova restaura a seleção e a câmera (tolerância 0,02).

## Resultado
**37 testes, 37 aprovados** (35 cargas + federação + ponto de vista), 4,5 min. Tempos de carga (ms; "1ª" baixa e converte, "cache" é a 2ª abertura), em ordem de tamanho:

| Arquivo | Tamanho | 1ª | cache |
|---|---|---|---|
| ifc4/iso-referenceview/tessellation-with-individual-colors | 2,6 KB | 587 | 266 |
| ifc4/iso-referenceview/wall-with-opening-and-window | 12 KB | 546 | 241 |
| ifc2x3/Building-Architecture | 93 KB | 708 | 308 |
| ifc4/Building-Architecture | 142 KB | 772 | 231 |
| ifc4/Building-Structural | 185 KB | 841 | 290 |
| ifc4x3/Building-Architecture | 142 KB | 659 | 291 |
| ifc4/Building-Landscaping | 1,0 MB | 745 | 216 |
| ifc4/Infra-Bridge | 1,7 MB | 884 | 300 |
| ifc4/Infra-Landscaping (maior) | 2,3 MB | 1 090 | 362 |
| ifc4x3/Infra-Landscaping | 2,3 MB | 1 193 | 307 |

A lista completa dos 35 está na saída do teste (`[ifc-reais] arquivo⇥bytes⇥1ª⇥cache`). Todos abriram em menos de 1,2 s na primeira vez; o custo fixo (worker e WASM) domina nesses tamanhos.

## Limites desta verificação (o que ela **não** prova)
- São cenas didáticas de 3 KB a 2,3 MB. Não substituem um IFC de projeto real (Revit, Archicad, Allplan) com dezenas de megabytes, famílias complexas e propriedades de fabricante. A medição de modelos grandes (30 mil elementos, 19,8 MB) está em `docs/test-reports/2.2.md`; 200 MB fica para a etapa 7.1.
- Não conferimos o número de elementos desenhados contra o IfcOpenShell (ele não está instalado nesta VM); a checagem é "o canvas muda" e "sem erro".
- Renderização por software: tempos de GPU real serão menores.

## Como rodar com os seus próprios IFCs
```bash
dev/tools/fetch-bsi-samples.sh                      # baixa e confere os 35 arquivos da buildingSMART
source ~/.nc-dev-credentials; export DEV_USER_PASS ADMIN_PASS NC_URL
npx playwright test tests/e2e/viewer-bsi.spec.ts --trace off
# um IFC seu (medição de tempo da 1ª e 2ª abertura, ver viewer-ifc.spec.ts):
BIMCDE_LARGE_IFC=/caminho/modelo.ifc npx playwright test tests/e2e/viewer-ifc.spec.ts --trace off
```
**Nunca** commite modelos de projetos reais: o repositório é público (AGENTS.md §0.5). `tests/fixtures/large/` já é ignorado pelo git.
