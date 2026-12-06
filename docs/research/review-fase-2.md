# Revisão N3 de fim da fase 2 (visualizadores)

- **Data:** 2026-12-06 · **Escopo:** etapas 2.1 a 2.5 (rotas de conteúdo e fragments, cache, listagem de modelos, visualizador 3D e PDF, pontos de entrada, empacotamento).
- **Revisor:** subagente Opus (nível N3), com leitura do código e do relatório de cada etapa. O relatório do subagente é tratado como dado; cada achado abaixo foi reproduzido ou conferido no código antes de ser corrigido.

## Achados e tratamento

| Id | Gravidade | Achado | Tratamento |
|---|---|---|---|
| ALTO-1 | Alta | `FragmentCacheService::canDownload()` nunca bloqueava: o storage do arquivo compartilhado vem embrulhado (`OCA\Files_Trashbin\Storage`), então `$storage instanceof ISharedStorage` era falso e a função devolvia "pode baixar". Um destinatário de compartilhamento "somente visualização" (download desligado) baixava o `.ifc` por `/content` e `/fragments`, contornando o bloqueio do WebDAV. | **Corrigido.** Desembrulha com `getInstanceOfStorage(ISharedStorage::class)` e nega se não conseguir (falha fechada). `FragmentController` aplica a checagem em `/content`, `GET /fragments` e `PUT /fragments` (antes de ler o corpo). Teste com compartilhamento real sem download (403 nas três rotas). |
| ALTO-2 | Alta | O cache compartilhado não tinha teto global: a cota existia só por usuário, então escritores com permissão podiam encher o disco. | **Corrigido.** `fragments_shared_max_mb` (padrão 4096) conferido no `store()` contando a entrada antiga do mesmo arquivo uma vez só; 413 acima do teto. Documentado no guia do administrador. Teste. |
| MÉDIO-1 | Média | `canWriteShared()` aceitava UPDATE em qualquer arquivo; um arquivo da pasta pessoal do usuário (fora de obra) podia alimentar o cache compartilhado. | **Corrigido.** Exige que o arquivo pertença a uma obra (`FileContextService::resolve`) e UPDATE, ou papel `admin`/`lead`. Teste: arquivo pessoal grava só no escopo `user`. |
| MÉDIO-2 | Média | A listagem de modelos devolvia o nome do arquivo da conta dona, não o que o usuário vê (renomeações por compartilhamento). Além disso, a busca percorria quantos `.ifc` existissem. | **Corrigido.** `name` vem do nó resolvido na home do usuário; `MAX_EXAMINED = 5000` nós por consulta. |
| MÉDIO-3 | Média | `make appstore` podia empacotar `js/` e `css/` velhos do disco. | **Corrigido.** O alvo apaga `js` e `css` e refaz o build antes de empacotar. |
| BAIXO-1 | Baixa | Gravações concorrentes do mesmo `.frag` (dois escritores) podem se sobrepor: não há trava. | **Aceito e registrado.** O `.json` é gravado por último e a leitura exige os dois arquivos; o pior caso é uma entrada descartada e refeita. Revisitar na fase 7.1 (desempenho e robustez). |
| BAIXO-2 | Baixa | A listagem de modelos é O(N) em obras muito grandes. | **Aceito.** Limitado por `MAX_EXAMINED` e `MAX_RESULTS`; índice/consulta própria fica para a 7.1. |
| INFO-1 | Info | O conteúdo de um `.frag` do cache compartilhado não é verificado contra o IFC. | **Aceito (R-12).** Só quem edita o arquivo ou é `admin`/`lead` grava no compartilhado; o visualizador oferece "Recarregar do IFC original". Citado no runbook. |
| INFO-2 | Info | pdf.js e three.js rodam no navegador com dados do servidor: conferir CSP e sanitização. | **Conferido.** CSP só na página do visualizador (sem `unsafe-eval`; `wasm-unsafe-eval` e `worker-src blob:` só ali); sem `isEvalSupported`; texto do PDF inserido como texto, nunca HTML. |

## Descoberta extra (não veio do revisor)

`CommandsTest::testAccessCheckMatchesNextcloud` falhava de forma determinística na suíte completa. Não era interferência de e2e (como dito nos relatórios 2.3 e 2.4): um teste anterior (`FragmentApiTest`, via `purgeStale`) deixava o sistema de arquivos de um usuário montado sem os shares da obra criada depois. Corrigido com `\OC_Util::tearDownFS()` no início da verificação; LESSONS atualizado.

## Resultado

Nenhum achado alto ou médio fica em aberto. O que fica adiado (BAIXO-1/2) está no backlog da etapa 7.1.
