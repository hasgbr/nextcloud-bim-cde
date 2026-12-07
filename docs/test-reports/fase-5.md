# Relatório consolidado — Fase 5: fluxo ISO 19650 / ABNT PR 1015

- **Etapas:** 5.1 a 5.11 · **Ambiente:** Nextcloud 35.0.3 (instância de dev, contas fictícias do seed) · **App:** 0.5.0
- **Fontes:** `docs/test-reports/5.1.md` a `5.11.md`, `docs/research/review-fase-5.md`, `docs/workflow.md`, `docs/packages.md`, `docs/archive.md`, `docs/audit-chain.md`, `docs/integrity.md`, `PROGRESS.md`, `CHANGELOG.md`, `LESSONS.md`, `docs/demo-script.md`.
- **Regra deste documento:** os números por etapa vêm dos relatórios de cada uma; os totais do fechamento foram medidos em 2026-12-07 e estão marcados como tal.

## 1. Resumo

- Metadados de contêiner neutros de idioma, com letras e rótulos de estado só na exibição (pt_BR `C01`, en `S01`) e documentos oficiais no idioma da obra (5.1).
- Convenção de nomenclatura configurável por obra, sem expressão regular livre (5.2).
- **Decisão A:** enviar → congelar em `_STAGING` → aprovar para compartilhar, com cópia verificada por SHA-256, execução assíncrona e retomável (5.3); histórico imutável e tags de sistema (5.4); checklist de revisão e conferência do esquema IFC (5.7).
- **Decisão B:** pacotes de entrega decididos por inteiro (autorizar → aceitar), publicação idempotente, relatório em PDF (5.5).
- Arquivamento, retenção e encerramento da obra (5.6); plano de entregas TIDP/MIDP (5.8); troca de metadados CSV/XLSX (5.9).
- Auditoria com hash encadeado, exportação assinada, relatório de participação e auditoria de leituras (5.10); verificação de integridade diária e `occ` de consistência (5.11).
- Uma revisão N3 de fim de fase; os achados altos e os baratos foram corrigidos antes do fechamento (§5).

## 2. Tabela por etapa

| Etapa | PR | Entrega | Relatório |
|---|---|---|---|
| 5.1 | #46 | Migration `Version000500`, `ContainerState`, `RevisionCalculator`, `StateFormatter` (PHP/TS), adequação | [5.1.md](5.1.md) |
| 5.2 | #47 | `lib/Naming/`, `NamingService`, classificação por CSV, aba "Nomes de arquivo" | [5.2.md](5.2.md) |
| 5.3 | #48 | `ContainerStateMachine`, `ReviewService`, `ReviewJob`, aba "Revisões", envio pela aba CDE do Files | [5.3.md](5.3.md) |
| 5.4 | #49 | `ContainerHistoryService`, `ContainerTagger`, linha do tempo e metadados na aba CDE | [5.4.md](5.4.md) |
| 5.5 | #51 | `PackageService`, `PackageStateMachine`, `PackageJob`, `SimplePdf` (ADR-005) | [5.5.md](5.5.md) |
| 5.6 | #52 | `ArchiveService`, `ProjectClosureService`, aba "Arquivo" | [5.6.md](5.6.md) |
| 5.7 | #53 | `StepHeader`, `ReviewChecklistService`, critérios no diálogo de aprovação | [5.7.md](5.7.md) |
| 5.8 | #54 | `DeliverableService`, CSV/XLSX próprios (ADR-006), aba "Entregas" | [5.8.md](5.8.md) |
| 5.9 | #55 | `MetadataExchangeService`, aba "Metadados" | [5.9.md](5.9.md) |
| 5.10 | #56 | `lib/Audit/*` (ADR-007), `occ bimcde:audit:verify`/`export`, relatório de participação | [5.10.md](5.10.md) |
| 5.11 | #57 | `IntegrityService`/`IntegrityJob`, `occ bimcde:integrity:verify`/`consistency:check`, aviso aos administradores (ADR-008) | [5.11.md](5.11.md) |

Migrations da fase: `Version000500` a `Version000505` e `Version000510` (duas). Decisões de arquitetura: ADR-005 a ADR-008.

## 3. Totais no fechamento (medidos em 2026-12-07)

| Suíte | Resultado |
|---|---|
| PHPUnit unit | 518 testes, 2330 asserções, OK |
| Vitest | 183 testes em 34 arquivos, OK |
| PHPUnit server (suíte completa) | 285 testes, 4330 asserções, 2 pulados (cliente de sync e desempenho opcionais), 1 incompleto: só o `IntegrityTest` falhou, por causa das montagens em cache de classes anteriores no mesmo processo (corrigido; reexecutado depois de uma classe que polui o sistema de arquivos: 15 testes, 288 asserções, OK). As classes tocadas pelas correções da revisão N3 (Review, Package, Archive, Deliverable, BcfPhase3Review) foram reexecutadas e passam |
| e2e Playwright | 104 testes: 103 passaram, 1 pulado; `bcf-import` falhou uma vez na execução completa (clique no código da obra, intermitente) e passou ao ser reexecutado sozinho |
| Lint (PHP cs, ESLint: 0 erros, 77 avisos de base), Psalm, l10n, `check-private-api`, `forbidden-strings` | OK |
| Varredura de segredos no histórico (gitleaks) | feita pelo CI (job Privacy) a cada PR; o binário local não está instalado (a varredura completa do histórico continua uma pendência opcional do usuário) |
| Integration (CI, `main`) | `f070101` (5.10): verde; a execução do fechamento está registrada em `PROGRESS.md` quando a release sair |

Desempenho dos testes: o `IntegrityTest` caiu de 275 s para 71 s ao montar a obra uma vez por classe e criar o fluxo pelos serviços (LESSONS 5.11).

## 4. Decisões de arquitetura da fase

- **Banco neutro de idioma.** Estado e números (`wip`/`shared`/`published`/`archived`, `rev`, `version`) nunca carregam letra ou rótulo; a exibição é do `StateFormatter`, no idioma de quem lê, e os documentos oficiais (transmittal, relatório final, registro de metadados) usam o idioma da obra.
- **Nada do que é decidido muda por baixo.** O conteúdo é revisado no que foi congelado (`_STAGING`), nunca no arquivo vivo do WIP; toda substituição em C/P é precedida de uma cópia arquivada conferida contra o SHA-256 **registrado**; o pacote publica o arquivo compartilhado conferido.
- **Execuções retomáveis e idempotentes** (revisão, pacote, encerramento): reservas por token, passos que reconhecem pelo SHA-256 o que já foi feito, um único commit no banco por decisão.
- **PDF e planilhas próprios** (ADR-005/006): sem dependência nova com superfície de ataque; limites contra zip bomb e XML hostil.
- **Trilha encadeada** (ADR-007): HMAC por registro, cadeia por obra, ponta travada; a exportação assinada serve de âncora fora do servidor.
- **Integridade** (ADR-008): conferir as cópias vigentes contra o registro, amostragem diária de 10% mais tudo o que mudou, janela de graça, avisos só aos administradores.

## 5. Revisão N3

Revisão de fim de fase (Opus, `docs/research/review-fase-5.md`): **não etiquetar sem F1, F2 e a arrumação do release (R1)**; nenhum IDOR, XSS, SQL concatenado nem injeção de fórmula; matriz de papéis das rotas confere com o plano.

| Achado | Gravidade | Tratamento |
|---|---|---|
| F1 aprovação retomada depois da troca pode voltar a `pending` | alta | **corrigido** (`swapStarted`; teste novo) |
| F2 aceitação de pacote retomada depois de itens colocados pode voltar a `authorized` | alta | **corrigido** (`publicationStarted`, `fail()` em vez de `revert()`; teste novo) |
| R1 versão 0.5.0, `demo-script.md`, este relatório | alta | **feito** |
| F3 reserva da revisão não é renovada em cópias longas | média | **adiado para 0.5.1** (hipótese: exige cópia mais longa que `review_stuck_minutes`) |
| F4 encerramento ignora pedidos em `freezing` | média | **corrigido** (bloqueador + `assertWorkflow` no job; teste novo) |
| F5 plano de entregas editável depois do encerramento | baixa | **corrigido** (409; teste novo) |
| F6 importação de metadados altera arquivados e não audita o valor anterior | baixa | adiado (0.5.1) |
| F7 linha do tempo mostra rejeições do WIP a outras equipes e ao leitor | baixa | adiado (0.5.1); documentar a visibilidade |
| F8 corrida arquivar × aprovar (hipótese) | baixa | adiado (0.5.1) |
| F9 `$counts` sem inicialização; importação de entregáveis sem transação | baixa | **corrigido** |
| F10 sem aviso de pacote enviado ao `lead`; rejeição não avisa quem montou | baixa | adiado (0.5.1) |
| F11 mitigações de R-26 (equivalente no outro idioma, busca nas duas formas) | baixa | adiado, registrado aqui e em `docs/container-model.md` |
| F12 `document_language` sem tela; caminho de arquivamento recalculado | informativo | adiado; documentação corrigida (`workflow.md`) |
| F13 exportação TIDP/MIDP no idioma de quem exporta | informativo | adiado (documentado em `deliverables.md`) |
| F14 esquema IFC só confere a extensão `ifc` | informativo | adiado |
| F15 adiamento por contêiner sem limite na integridade | informativo | adiado; documentação corrigida (`integrity.md`) |
| F16 leitura de XLSX em UTF-16 e uso de memória | informativo | adiado |
| F17 lixeira da conta de serviço guarda cópias descartadas | informativo | adiado; orientação ao administrador |
| F18 `review.self_approved` gravado antes do fim da aprovação | informativo | adiado |
| T1, T2, T4 (lacunas de teste de F1, F2, F4, F5) | alta/média | cobertas por testes novos; T3, T5–T8 adiadas |

## 6. Riscos e pontos incertos

- **Adiados para 0.5.1:** F3, F6, F7, F8, F10 a F18 e T3/T5–T8 (ver §5).
- Sem `occ` para abortar um pedido preso em `approving` ou um pacote preso em `accepting`: a recuperação é automática (job a cada 10 min), mas uma causa permanente exige intervenção do administrador.
- Quem altera arquivo **e** banco esconde a adulteração; usar a exportação assinada da trilha e o backup (limites de `docs/audit-chain.md` e `docs/integrity.md`).
- O mtime pode ser ajustado por quem tem acesso ao disco: só a amostra diária e o `--full` pegam; a primeira execução lê tudo.
- Pendências funcionais conhecidas: notificações e painel de entregas (D-3), alertas de retenção, vínculo BCF na rejeição (ISO-12), índice único composto de revisões no Oracle, paginação das listas, adequação não atualizada na publicação, aviso de nome ao salvar no WIP, coluna de estado na lista do Files, reabertura de obra, comparação com a revisão anterior e IDS, datas seriais do Excel.

## 7. Pendências com o usuário

1. Criar a tag e a release **`v0.5-beta`** (pré-lançamento) em GitHub › Releases, apontando para o commit de fechamento na `main`; o workflow `Release package` anexa `bimcde-0.5.0.tar.gz` e o `.sha256`. A criação de tags e releases é recusada (403) na sessão do agente.
2. Continuam pendentes `v0.3` (nova), `v0.2` e `v0.1-alpha` (sem arquivos): rodar Actions › Release package com cada tag.
3. Apagar as branches `tmp-v0.2`, `tmp-v0.3`, `tmp-v0.4`, `debug/ci-activity` e `fix/ci-due-dates-diag`.
4. Opcional: varredura gitleaks do histórico completo.
