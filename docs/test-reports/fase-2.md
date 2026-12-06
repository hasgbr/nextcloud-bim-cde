# Relatório consolidado — Fase 2: visualizadores (IFC 3D, PDF e imagens)

- **Etapas:** 2.1 a 2.5 · **Ambiente:** Nextcloud 35.0.3 (instância de dev, contas fictícias do seed) · **App:** 0.2.0
- **Fontes:** `docs/test-reports/2.1.md` a `2.5.md`, `docs/research/review-fase-2.md`, `PROGRESS.md`, `CHANGELOG.md`, `LESSONS.md`, `docs/architecture.md`.
- **Regra deste documento:** números das etapas vêm dos relatórios de cada uma; os do fechamento foram medidos em 2026-12-06 e estão marcados como tal.

## 1. Resumo

- Página própria do visualizador (`/apps/bimcde/viewer`) com CSP restrito a ela, bundles separados e todos os recursos (WASM do web-ifc, workers, pdf.js) servidos pelo próprio app, sem CDN (2.1).
- Carga de IFC com cache de fragments: abre o `.frag` guardado ou converte no navegador e guarda em segundo plano; cache compartilhado só para quem edita ou é `admin`/`lead` (R-12) e cache por usuário para os demais (2.2).
- Ferramentas 3D: navegação, propriedades (GlobalId, atributos, Psets), árvore espacial com visibilidade, ocultar/isolar, cortes, medições de distância, área e volume, e federação de modelos da obra (2.3).
- Visualizador de PDF e imagens: páginas sob demanda, miniaturas, zoom, rotação, busca, camada SVG para as marcações da fase 3 e comparação de revisões (2.4).
- Pontos de entrada: ação "Abrir no visualizador BIM" no app Arquivos e botão "Abrir modelo federado" na obra (2.5).
- A revisão N3 de fim de fase achou um **bug de segurança real** (o bloqueio de "somente visualização" nunca valia nas rotas de conteúdo e fragments) e quatro problemas médios; todos corrigidos neste fechamento (seção 5).

## 2. Tabela por etapa

| Etapa | PR | Entrega | Relatório |
|---|---|---|---|
| 2.1 | #24 | Página do viewer, CSP, assets locais, dependências nas últimas versões fixadas | [2.1.md](2.1.md) |
| 2.2 | #25 | `content` e `fragments` (GET/PUT), `FragmentCacheService`, limpeza semanal, `IfcEngine.loadFile` | [2.2.md](2.2.md) |
| 2.3 | #26 | Propriedades, árvore, visibilidade, cortes, medições, federação (`GET …/models`) | [2.3.md](2.3.md) |
| 2.4 | #27 | Visualizador de PDF e imagens, comparação de revisões | [2.4.md](2.4.md) |
| 2.5 | #28 | Ação no Files e botão da obra | [2.5.md](2.5.md) |

## 3. Totais no fechamento (medidos em 2026-12-06)

| Suíte | Resultado |
|---|---|
| PHPUnit unit | 163 testes, 330 asserções, OK |
| Vitest | 66 testes em 16 arquivos, OK |
| PHPUnit server (Nextcloud carregado, suíte completa, 7 min 32 s) | 95 testes, 1146 asserções, OK, 2 pulados (cliente de sync e desempenho opcionais, como antes) |
| e2e Playwright (suíte completa) | 32 testes: 31 OK, 1 pulado (IFC grande, só com `BIMCDE_LARGE_IFC`). Última medição do 2.2 neste ambiente: 1ª abertura 603 ms, 2ª (cache) 164 ms (27%) |
| Lint (PHP cs, ESLint), Psalm, l10n, `check-private-api`, `forbidden-strings` | OK |

Tamanho dos pacotes (gzip): `ifcPage` ≈ 842 KB (three.js e That Open, só na página de IFC), `pdfPage` ≈ 140 KB (pdf.js, só na de PDF), `bimcde-main` 86 KB (limite do plano: 300 KB).

## 4. Decisões de arquitetura da fase

- O visualizador é uma página própria do app, não o modal do app Viewer (D6), para controlar CSP, WASM e workers.
- As rotas de conteúdo e fragments são internas (sessão + CSRF), resolvem o arquivo sempre pela home do usuário e respondem 404 idêntico para "inexistente" e "sem acesso".
- O cache de fragments guarda o resultado do navegador; por isso ele é tratado como entrada não confiável (R-12) e fica por usuário salvo para quem tem escrita (seção 5, INFO-1).
- PDF: pdf.js 6.x com assets locais; as marcações da fase 3 usarão a camada SVG por página, em coordenadas 0..1.

## 5. Revisão N3 de fim de fase

Detalhes e tratamento item a item em [`docs/research/review-fase-2.md`](../research/review-fase-2.md).

| Gravidade | Achado | Estado |
|---|---|---|
| Alta | "Somente visualização" não bloqueava `/content` e `/fragments` (storage embrulhado) | Corrigido, com teste de compartilhamento real |
| Alta | Cache compartilhado sem teto global | Corrigido (`fragments_shared_max_mb`, 4096 MB) |
| Média | Arquivo pessoal alimentava o cache compartilhado | Corrigido (exige obra) |
| Média | Nome de arquivo da conta dona na listagem de modelos; sem limite de nós | Corrigido |
| Média | Empacotamento podia levar `js/` e `css/` velhos | Corrigido |
| Baixa | Gravações concorrentes do mesmo `.frag` sem trava; listagem O(N) | Aceito, backlog da 7.1 |
| Info | `.frag` do cache compartilhado não é verificado contra o IFC | Aceito (R-12), com "Recarregar do IFC original" |

Falha encontrada à parte: `CommandsTest::testAccessCheckMatchesNextcloud` falhava de forma determinística na suíte completa. Os relatórios 2.3 e 2.4 atribuíam isso a interferência de e2e em paralelo; a causa real era estado de montagem deixado por um teste anterior no mesmo processo. Corrigido e registrado em LESSONS.

## 6. Riscos e pontos incertos

- **Navegador:** IFC muito grande depende da memória da aba (R-24). Medido 30 mil pilares (20 MB): 2ª abertura em 16% do tempo da 1ª (2.2). Os 200 MB do plano ficam para a 7.1.
- **Cache compartilhado:** o conteúdo pode divergir do IFC se alguém com escrita enviar um `.frag` errado; o limite é a confiança em quem tem escrita (R-12).
- **Comparação de PDF** depende de canvas do navegador; páginas grandes são limitadas a 16 Mpixels (2.4).
- Medidas e e2e de IFC grande (`BIMCDE_LARGE_IFC`) não rodam no CI.

## 7. Pendências com o usuário

1. Anexar o pacote à release `v0.1-alpha` (Actions › Release package › Run workflow, tag `v0.1-alpha`); a release existe sem arquivos.
2. Nada na fase 2 exige decisão de produto; os itens adiados estão no backlog da 7.1.
