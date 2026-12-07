# Changelog

Todas as mudanças relevantes deste projeto são documentadas aqui.
Formato: [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) · Versionamento: [SemVer](https://semver.org/lang/pt-BR/).

## [Unreleased]

### Added
- Pacotes de entrega, decisão B (etapa 5.5): a parte fornecedora líder autoriza e a parte requerente aceita o **pacote inteiro** de contêineres compartilhados (não há aceitação parcial). O envio congela revisão, `sha256` e tamanho de cada item e reserva os contêineres (índice único, um pacote aberto por contêiner; aprovar de novo ou retirar para o WIP é recusado enquanto isso); aceitar publica cada item em `02_PUBLICADO` (revisão `Pnn`), arquivando antes o publicado anterior em `03_ARQUIVADO/<EQUIPE>/<ID>/<Pnn>/`, conferindo o `sha256` na origem e no destino e gravando a decisão (`authorized`/`rejected`/`accepted`) no histórico imutável. Pacotes grandes (mais de 5 itens ou acima de `review_async_bytes`) são publicados por `PackageJob`, de forma idempotente e retomável (`ReviewRecoveryJob`). A publicação é decidida por inteiro: verificação prévia de todos os itens, preparação fora de `02_PUBLICADO`, troca por renomeação e um único commit no banco (se a verificação recusa, o pacote volta a `authorized` sem ter tocado em nada); reserva com token que detecta a perda, commit condicional e trava da linha do contêiner no envio. Relatório do pacote em PDF no idioma dos documentos da obra, gerado por um escritor próprio e mínimo (ADR-005). Migration `Version000504` (tabelas `bimcde_packages` e `bimcde_pkg_items`), rotas internas `…/packages`, aba "Pacotes" na obra, linha do tempo do contêiner com `authorized`/`rejected`/`accepted` e links para a publicação vigente ou arquivada, guias do usuário (`pacotes.md`/`packages.md`), `docs/packages.md` e `docs/test-reports/5.5.md`.
- Histórico e metadados (etapa 5.4): a aba CDE do Files mostra o ID, o estado e a revisão, a adequação, a classificação e a linha do tempo imutável do contêiner (decisão, código no idioma de quem lê, autor, data, comentário, alterações pedidas, `sha256` e tamanho, com link para abrir cada revisão); rotas `GET …/containers/{id}` e `GET …/files/{fileId}/container`; tags de sistema "CDE: …" (não atribuíveis por usuários) espelham o estado para a busca do Files; a lista de contêineres e o histórico usam a mesma regra de visibilidade, e a lista deixou de expor os ids dos arquivos do WIP. Sem migration. Documentação em `docs/workflow.md`.
- Fluxo de revisão, decisão A (etapa 5.3): enviar um arquivo do WIP para revisão (confere o nome e **congela** o conteúdo em `_STAGING`, fora de qualquer compartilhamento), o líder da equipe aprova ou rejeita (o autor não aprova o próprio envio, salvo opção da obra); aprovar arquiva a revisão compartilhada anterior em `03_ARQUIVADO`, copia o arquivo congelado para `01_COMPARTILHADO` com conferência de `sha256` e grava a revisão numa só transação; rejeitar exige motivo e aceita lista de alterações; retirar um contêiner compartilhado de volta ao WIP; execução assíncrona e reentrante (`ReviewJob`) acima de 50 MiB; decisões concorrentes resolvidas por atualização condicional; uma revisão aberta por contêiner. Aba "Revisões" na obra e formulário "Enviar para revisão" na aba CDE do Files. Pedidos presos por uma queda do processo são retomados por `ReviewRecoveryJob` (a cada 10 minutos); a troca do arquivo compartilhado é feita sob nome provisório conferido e nunca apaga um arquivo que não seja a revisão registrada; os metadados propostos só valem na aprovação. Migrations `Version000502` (`bimcde_reviews`) e `Version000503` (`touched_at`, `proposed`). Revisão N3 em `docs/research/review-5.3.md`. Documentação em `docs/workflow.md`.
- Convenção de nomenclatura (etapa 5.2): cada obra define o delimitador e os campos do ID do contêiner (lista de códigos ou conjunto de caracteres e comprimento; sem expressão regular livre); `NamingValidator` confere nomes e devolve todos os problemas, com mensagens no idioma de quem lê; aba "Nomes de arquivo" na obra (ler, conferir um nome, editar para o administrador); tabela de classificação por obra importada de CSV (tudo ou nada, 2 MB, 20 000 linhas) com busca. Migration `Version000501`. Documentação em `docs/naming.md`.
- Metadados de contêiner (etapa 5.1): tabelas `bimcde_containers`, `bimcde_container_revisions` (somente inserção) e `bimcde_suitability_codes` (migration `Version000500`); estado e revisões neutros de idioma, `RevisionCalculator` e `StateFormatter` (PHP e TypeScript) que exibem `E/C01/C02.01/P01` em pt_BR e `W/S01/S02.01/P01` em inglês; códigos de adequação padrão e próprios da obra. Documentação em `docs/container-model.md`. Sem rotas nem interface ainda.
- Testes com IFCs reais: `dev/tools/fetch-bsi-samples.sh` baixa os 35 IFCs de exemplo da buildingSMART (CC BY 4.0, commit fixado, sha256 conferido; não versionados) e `tests/e2e/viewer-bsi.spec.ts` carrega cada um no visualizador (IFC2X3, IFC4, IFC4X3), federa três disciplinas e faz a ida e volta de um ponto de vista 3D. Relatório em `docs/test-reports/ifc-reais.md`.

### Fixed
- O download do arquivo congelado (aba Revisões) e do relatório do pacote falhava com 412: as rotas exigem o token CSRF, que um link direto não envia. A interface passa a baixar pelo `axios` (`downloadFile`), com o nome do `Content-Disposition`.
- Testes do Activity leem o fluxo pelo filtro do app (no runner de CI as atividades de arquivos escondiam as do app).

## [0.4.0] - 2026-12-06

Fase 4 completa: notificações. Tag `v0.4` (a criar). O pacote instalável (`bimcde-0.4.0.tar.gz` + `.sha256`) é anexado pelo workflow `Release package` ao publicar a release. **Atualização:** o app traz a migration `Version000400` (tabela `bimcde_due_notices`); rodar `occ upgrade`. Recomenda-se o cron do sistema (o job de prazos roda a cada 6 horas).

### Security
- Revisão N3 da fase 4 (`docs/research/review-fase-4.md`): o título do apontamento, que fica gravado no sino e no Activity, deixa de aparecer para quem perdeu o acesso à obra (o aviso some); falha com um destinatário não impede os demais nem o Activity; papéis em cache são limpos a cada execução do job de prazos (processo de longa duração).

### Changed
- Avisos de "venceu" só até 7 dias depois do prazo (sem rajada de avisos de atrasos antigos na atualização ou depois de uma importação); reatribuir o apontamento rearma os avisos de prazo; o job de prazos roda a cada 6 horas; o widget lê primeiro os apontamentos mais atrasados; as opções do Activity deixam de oferecer a caixa "fluxo" (o NC 35 não a aplica).

### Added
- Prazos e painel (etapa 4.4): job diário `DueDatesJob` avisa o responsável quando o prazo de um apontamento aberto está entre 1 e 3 dias, é hoje ou venceu (uma vez por tipo e por prazo, idempotente por registro em `bimcde_due_notices`; mudar o prazo rearma), pelo sino, Activity e e-mail; widget do painel "Meus apontamentos e pendências" com os apontamentos abertos do usuário, os atrasados primeiro. Migration `Version000400`.
- Activity e e-mail (etapa 4.3): os eventos de apontamentos e participação entram no fluxo do app Activity (filtro "CDE BIM") no idioma de quem lê, com seis opções em Configurações pessoais › Notificações; atribuição e menção vão por e-mail por padrão, as demais só se o usuário ligar, no digest do Activity. Quem recebe o quê passou a ser decidido num só lugar (`DeliveryPlanner`), usado pelo sino e pelo Activity.
- Notificações do sino (etapa 4.2): apontamento atribuído, situação alterada, comentário, menção, apontamento novo (para a coordenação), participação adicionada ou encerrada; textos no idioma do destinatário, com link para o apontamento; menção substitui o aviso de comentário; leitores e quem saiu da obra não recebem títulos. Textos e destinatários dos eventos de contêiner e pacote já prontos para a fase 5. Matriz em `docs/notifications.md`.
- Barramento de eventos do app (etapa 4.1): eventos tipados e neutros de idioma em `lib/Event/` (apontamento criado, atribuído, situação alterada, comentário, menção, prazo, participação adicionada/encerrada e, para a fase 5, contêiner e pacote), disparados pelos serviços depois de gravar; `EventBus` isola falhas dos ouvintes; menções `@uid` lidas no servidor (só quem participa e vê apontamentos). Catálogo em `docs/notifications.md`.

## [0.3.0] - 2026-12-06

Fase 3 completa: apontamentos (BCF). Tag `v0.3` (a criar). O pacote instalável (`bimcde-0.3.0.tar.gz` + `.sha256`) é anexado pelo workflow `Release package` ao publicar a release.

### Security
- Revisão N3 da fase 3 (`docs/research/review-fase-3.md`): obra encerrada passa a ser somente leitura em toda a API de apontamentos (inclusive as listas da obra); ponto de vista de PDF não entrega imagem nem marcação a quem não vê o arquivo; excluir comentário ou ponto de vista de outra pessoa deixa rastro no histórico e na auditoria; alterar as listas da obra é auditado e validado (comprimento, espaços); texto sem caracteres de controle.
- Exportação limitada (5000 apontamentos, 512 MB) e em fluxo, sem manter todos os XML na memória.

### Changed
- Migration `Version000300`: índice em `bimcde_related_topics(related_guid)`.
- Exportação BCF: título vazio sai como `(untitled)`, `document_name` vem do arquivo visível, BCF 2.1 marca `isExternal` nas URLs.
- A tela de apontamentos mostra os novos eventos do histórico ("excluiu um comentário", "excluiu um ponto de vista").

### Fixed
- Visualizador de PDF: o ajuste à largura inicial é refeito quando o painel de apontamentos entra, e a rolagem programática (miniatura, link) não troca mais a página pedida.
- As imagens dos pontos de vista (`…/viewpoints/{guid}/snapshot`) só abriam com o token CSRF, que o `<img>` do navegador não envia; a rota é leitura e agora aceita só a sessão (`NoCSRFRequired`).

### Added
- Importação `.bcfzip` (etapa 3.7): botão **Importar BCF** na aba de apontamentos (rota `POST /apps/bimcde/bcf/import/{código}`) lê BCF 2.0, 2.1 e 3.0 com política por GUID (pular, atualizar sem apagar, ou importar de novo) e devolve um relatório com contagens, notas e avisos. Zip tratado como hostil (zip-slip, bomba de compressão, entidades XML, tetos de tamanho); autores só viram usuários do Nextcloud para quem gerencia a obra ou para o próprio e-mail (R-13); GUID de outra obra nunca é tocado; valores fora das listas da obra são ajustados e informados. Endurecida depois da revisão N3 (orçamento de bytes realmente descomprimidos, recusa de UTF-16/DOCTYPE, `overwrite` só com os campos do arquivo, ligações só em apontamentos que o importador pode alterar, imagens sob nome novo). Todos os arquivos de teste oficiais do BCF-XML importam (`dev/tools/fetch-bcf-testcases.sh`) e exportar → importar → exportar dá XML equivalente.
- Exportação `.bcfzip` (etapa 3.6): botões **Exportar BCF 3.0 / 2.1** na aba de apontamentos baixam os apontamentos do filtro (rota `GET /apps/bimcde/bcf/export/{código}`) com comentários, arquivos, referências, pontos de vista 3D (câmera, seleção, visibilidade, cores, cortes) e imagens; marcações de PDF saem como imagem + referência + `bimcde-pdf-markup.json`. Os XML validam contra os XSD oficiais do BCF-XML (`dev/tools/fetch-bcf-xsd.sh`).
- Marcações em PDF (etapa 3.5): pino, retângulo, nuvem, seta e nota sobre a página, com cor, desfazer e limpar; criam apontamento (ponto de vista `pdf` com página, formas, imagem da região e referência ao documento) e reabrem pela miniatura ou pelo link da tela de apontamentos, com zoom e rotação (`src/viewer/pdf/`). O painel **Apontamentos** passou a servir também ao PDF.
- Pontos de vista 3D (etapa 3.4): o visualizador cria apontamentos a partir da vista (câmera, seleção por IfcGuid, visibilidade, cores, cortes e imagem) e reabre cada ponto de vista pela miniatura, pelo painel **Apontamentos** ou pelo link da tela de apontamentos (`/viewer?issue=&viewpoint=`). Conversão Y-up ↔ Z-up com matriz de coordenação base e vetor "para cima" real (`src/viewer/viewpoints/`).
- Interface de apontamentos (etapa 3.3): aba **Apontamentos** na obra com lista e quadro por situação, filtros, criação, detalhe (campos conforme o papel, comentários com menções, imagens dos pontos de vista, histórico) e exclusão pelo administrador. Guia do usuário em `docs/user-guide/*/issues.md` / `apontamentos.md`.
- API interna de apontamentos (etapa 3.2): 20 rotas no formato da BCF-API 3.0 (`/apps/bimcde/bcf/3.0/projects/{código}/…`) só com sessão + CSRF: apontamentos, comentários, pontos de vista 3D e PDF com imagem, arquivos, referências, ligações, histórico e extensões por obra; filtros OData (`$filter`, `$orderby`, `$top`, `$skip`); bloco `authorization`; respostas validadas contra os JSON Schemas oficiais. Ver `docs/api.md`.
- Modelo de dados dos apontamentos (etapa 3.1): tabelas `bimcde_topics`, `topic_files`, `comments`, `viewpoints`, `doc_refs`, `related_topics`, `proj_extensions` e `topic_events` (histórico somente inserção), com entidades e mappers; listas padrão em códigos neutros (`BcfDefaults`); `docs/bcf-model.md` com o mapeamento para a BCF 3.0. App 0.2.1.

## [0.2.0] - 2026-12-06

Fase 2 completa: visualizadores. Tag `v0.2` (a criar). O pacote instalável (`bimcde-0.2.0.tar.gz` + `.sha256`) é anexado pelo workflow `Release package` ao publicar a release; instalação em `docs/admin-guide/*/installation.md`.

### Security
- Compartilhamentos "somente visualização" (download desligado) agora também bloqueiam `GET …/files/{id}/content` e as rotas `…/fragments`: a checagem antiga nunca valia porque o storage do arquivo vem embrulhado (lixeira) e `instanceof` falhava; agora desembrulha com `getInstanceOfStorage` e, na dúvida, nega. Achado da revisão N3 da fase 2 (`docs/research/review-fase-2.md`).
- Cache de fragments compartilhado: só arquivos dentro de uma obra o alimentam (arquivos da pasta pessoal ficam no cache do próprio usuário) e há um teto global `fragments_shared_max_mb` (4096 MB), além da cota por usuário.

### Fixed
- Listagem de modelos devolve o nome do arquivo como o usuário o vê e examina no máximo 5000 nós por consulta.
- `make appstore` apaga `js/` e `css/` antes do build, para nunca empacotar artefatos velhos.
- Teste `CommandsTest::testAccessCheckMatchesNextcloud` falhava na suíte completa por estado de montagem deixado por teste anterior no mesmo processo (diagnóstico anterior de "interferência" estava errado).

### Added
- Pontos de entrada do visualizador (etapa 2.5): ação "Abrir no visualizador BIM" no menu do app Arquivos para IFC, PDF, PNG e JPG dentro de uma obra (nova aba) e botão "Abrir modelo federado" na página da obra, que abre o visualizador com a lista de modelos para federar.
- Visualizador de PDF e imagens (etapa 2.4): a página do visualizador escolhe o modo pelo tipo do arquivo e carrega só o necessário (pdf.js ~140 KB gz para documentos; o 3D só para IFC). PDF com páginas desenhadas sob demanda, miniaturas, zoom (25–500%), ajuste à largura, rotação, busca de texto sem diferenciar caixa e acentos (com destaque e navegação entre ocorrências), camada de texto selecionável e uma camada SVG por página (coordenadas 0..1, para as marcações da fase 3); JPG/PNG com zoom e rotação; comparação de duas revisões (diferença ou sobreposição com opacidade). Fontes padrão, CMaps e WASM do pdf.js servidos pelo próprio app. Fixtures novas: 2ª revisão do PDF e um PNG.
- Ferramentas do visualizador 3D (etapa 2.3): navegação (enquadrar, vistas padrão, perspectiva/ortográfica), seleção por clique com painel de propriedades (GlobalId, atributos e Psets), árvore espacial com olhos de visibilidade, ocultar/isolar/mostrar tudo, cortes por plano (quantos forem necessários), medições de distância, área e volume e federação de modelos (aba Modelos, `GET …/models?project=` com 403 uniforme e só os `.ifc` que o usuário enxerga). App 0.1.3. `docs/user-guide/*/viewer.md`, `docs/test-reports/2.3.md`.
- Carga de IFC e cache de fragments (etapa 2.2): `GET …/files/{id}/content` e `GET`/`PUT …/files/{id}/fragments` (rotas internas, 404 para quem não enxerga o arquivo); `IfcEngine.loadFile` abre o `.frag` em cache ou converte o IFC no navegador e guarda o resultado em segundo plano; cache compartilhado só para quem edita o arquivo ou é `admin`/`lead` e cache por usuário para os demais (R-12); entrada invalidada por etag, tamanho e mtime; limite `fragments_max_mb` (512 MB); job semanal de limpeza; barra de progresso traduzida e "Recarregar do IFC original". Medido com 30 mil pilares (20 MB): 2ª abertura em 16% do tempo da 1ª. `dev/tools/gen-large-ifc.py`.
- Visualizador (etapa 2.1): página `/apps/bimcde/viewer` com CSP próprio (`wasm-unsafe-eval` e workers só nela), bundle separado `bimcde-viewer`, `IfcEngine` com worker de fragments e WASM do web-ifc servidos do próprio app (`js/vendor/`, sem CDN), e dependências That Open, three.js e pdf.js nas últimas versões, fixadas.

### Changed
- Todo release passa a trazer o pacote instalável: `make appstore` gera `bimcde-<versão>.tar.gz` e o `.sha256` (sem `vendor/`, testes, docs nem segredos) e o workflow `Release package` anexa os dois à release publicada. Guia de instalação e atualização em `docs/admin-guide/*/instalacao.md` e `installation.md`; README com o link para instalar.
- CI: `actions/checkout`, `setup-node` e `upload-artifact` na v7 (Node 24), removendo o aviso de depreciação do Node 20.

## [0.1.0-alpha] - 2026-12-05

Primeira versão alfa (fase 1 completa): obras, equipes, papéis, estrutura ISO, shares nativos, máscara para obras legadas, importação e migração do legado, interface, aba no Files, segurança da conta dona e lixeira da obra. Tag `v0.1-alpha`.


### Fixed
- Máscara de storage (obras legadas): pastas acima de uma regra restritiva passam a ser estruturais (não podem ser renomeadas, movidas nem excluídas), o que impede contornar a regra renomeando a pasta acima (achado M2 da revisão da fase 1).

### Added
- Teste destrutivo da trava da conta dona (`dev/tools/test-cde-deletion.sh`), executado só no job de integração efêmero do CI (recusa rodar fora de instância descartável): occ e OCS bloqueados, arquivos, lixeira e shares intactos (sha256), destrava em 2 etapas e exclusão liberada uma vez.
- Segurança da fase 1 (etapa 1.9): conta de serviço protegida com `occ bimcde:service-account:harden` (senha aleatória descartada, e-mail removido, tokens revogados, login bloqueado por listener e job de hora em hora) e verificação "CDE BIM: conta de serviço e retenção de dados" no setup check; obra sensível com `occ bimcde:project:sensitive` (recusa links públicos, e-mail, federados, Teams, Talk e Deck na pasta da obra, por `RestrictInteractionEvent`); exclusão de conta encerra as participações dela, e grupo `bimcde-*` excluído fora do app é recriado e auditado; guia `docs/admin-guide/*/conta-dona.md`; `docs/test-reports/1.9.md`.
- Aba "CDE" no app Arquivos (etapa 1.8): mostra obra, área, equipe, papel e acesso do arquivo selecionado, ou "Fora de obra CDE"; rota `GET …/files/{fileId}/context` (404 para item inexistente ou invisível), `FileContextService`, `LoadSidebarListener`; traduzida em en e pt_BR; `docs/test-reports/1.8.md`.
- Interface Vue da etapa 1.7: lista de obras, assistente "Nova obra" em 5 passos (com "Nova obra" visível só para quem pode criar), página da obra com abas Membros, Equipes, Permissões (matriz em obra ISO, regras da máscara em obra legada e simulador de acesso) e Auditoria (só admin, com exportação CSV); rotas `GET …/permissions` e `PUT`/`DELETE …/rules`; `ProjectCreators` (`project_creators`); `docs/user-guide` e `docs/test-reports/1.7.md`; traduzida em en e pt_BR.
- Máscara de storage definitiva para obras legadas (etapa 1.6, camada 2, adendo do ADR-001): wrapper registrado por `BeforeFileSystemSetupEvent`, regras por equipe e papel com prefixo mais longo, SHARE sempre retirado, pastas acima da obra travadas, obra encerrada só leitura, *fail-closed* se o cálculo falhar, sem cache entre requisições (regra nova vale na requisição seguinte). Comandos `bimcde:project:mask` (liga/desliga e lista os shares fora do alcance), `bimcde:acl:set` e `bimcde:acl:list`; `docs/permissions.md`; matriz do spike como suíte permanente (`MaskTest`), com cliente de sync e medição de desempenho opcionais.
- API interna OCS (etapa 1.5): obras (listar, criar, ler, alterar), equipes, participações (adicionar, encerrar, listar), simulador de acesso e auditoria paginada em `/ocs/v2.php/apps/bimcde/api/v1`; obra inexistente e sem acesso dão a mesma resposta; configuração `project_creators`; `openapi.json` gerado pelo `nextcloud/openapi-extractor` e conferido no CI; `docs/api.md` (API **não** pública) e guia de configuração.
- Obras legadas (etapa 1.4, parte 2, ADR-004): `bimcde:project:import-legacy` (registra uma pasta existente sem mover nem compartilhar nada; regras por equipe para a máscara), `bimcde:project:migrate-legacy` (copia para a área Compartilhado de uma obra ISO conferindo sha256, simulação por padrão, relatório CSV, reexecução idempotente) e `dev/tools/compare-trees.py`.
- Comandos `occ` (etapa 1.4, parte 1): `bimcde:project:create|list`, `bimcde:team:add`, `bimcde:member:add|remove|list`, `bimcde:access:check` (papéis, grupos, shares que cobrem o caminho e permissão efetiva do Nextcloud) e `bimcde:repair` (pastas, grupos, shares, membros e montagens; `--dry-run` sem efeitos, `--fix-mounts`). Guia do administrador (`docs/admin-guide/*/occ.md`) e `docs/runbook.md`.
- Criação de obra na camada 1 (etapa 1.3): `ProjectService` (pastas na conta de serviço, grupos `bimcde-<id>-*`, shares nativos de grupo, equipes, compensação em caso de falha), `MemberService` (adicionar e encerrar participação), sincronização derivada dos grupos, montagens em `/CDE/<CÓDIGO> – <área>` na home dos membros e templates `iso-ptbr`/`iso-en` (ADR-003).
- Serviços de domínio (etapa 1.2): `ProjectAccessService` (papéis por obra, diretos e por grupo; `assertMember`/`assertRole`), `PathRuleResolver` (permissões da camada 2 por prefixo mais longo, pastas estruturais protegidas, rejeição de `..`), `Permission`, `Role` e `AuditService`; checagem de cobertura ≥ 90% (`composer run test:coverage`, pcov no CI).
- Banco de dados (etapa 1.1): tabelas `bimcde_*` (obras, equipes, membros, shares, regras da camada 2, auditoria somente inserção), entidades e mappers; suíte de testes "server" (Nextcloud carregado).
- Spike da máscara de storage (etapa 0.9): relatório `docs/test-reports/0.9.md` e ADR-001 (proposto). O código fica na branch `spike/mask`.
- CI (etapa 0.8): workflows `unit.yml` e `integration.yml` (Nextcloud 35 real no runner, seed, PHPUnit de integração e Playwright).
- Pesquisa `docs/research/thatopen.md` concluída (API verificada das libs That Open 3.6 / web-ifc 0.0.81).
- Pipeline de traduções (etapa 0.7, ADR-002): `dev/tools/l10n.py` (extract/merge/compile/check), `translationfiles/` e checagem no CI.
- Qualidade (etapa 0.6): php-cs-fixer (nextcloud/coding-standard), Psalm nível 4, PHPUnit unitário e de integração (base `IntegrationTestCase` com helpers WebDAV/OCS), checagem de API privada fora de `lib/Storage/` e workflow `lint.yml`.
- Scaffold do app (etapa 0.5): `appinfo/info.xml` (NC 35, PHP 8.3–8.5), `Application`, `PageController`, SPA Vue 3 (`src/`), ícones, traduções pt_BR iniciais, eslint/vitest/Playwright (smoke e2e) e `Makefile`.
- Dados de exemplo (etapa 0.3): `dev/seed.sh` (13 contas fictícias, obra legada compartilhada) e fixtures próprias CC0 geradas por `dev/tools/gen-fixtures.py` (5 IFC em IFC4/IFC2X3/IFC4X3 e prancha PDF).
- Estrutura inicial do repositório: plano (`docs/PLANO.md`), regras para agentes (`AGENTS.md`), controle de progresso e lições aprendidas.
- Hooks de privacidade (termos proibidos + gitleaks) e workflow de CI de privacidade.
- Pesquisa de base (etapa 0.4) em `docs/research/`: storage wrappers, compartilhamento, exclusão de usuário, frontend/CSP, notificações/Activity, fluxos OpenCDE e stub da That Open.
- Scripts da instância Nextcloud 35.0.3 de desenvolvimento (`dev/setup-nextcloud.sh`, `start.sh`, `occ`, `reset.sh`, `logs.sh`) e receptor SMTP de teste (`dev/tools/smtp-sink.py`, `mail.py`).

### Changed
- `bimcde:project:import-legacy` deixa a máscara desligada; ela é ligada depois, com `bimcde:project:mask --enable`.
- Plano ajustado com os achados da 0.4 (prioridade do wrapper, montagem via `VerifyMountPointEvent`, CSP por resposta, aba Web Component, tabela `topic_events`, colunas só em View própria).
- O Redis de dev grava o snapshot em `/var/lib/redis` (antes caía no repositório).
- Requisito de PHP do app ajustado para 8.3–8.5 (exigência do Nextcloud 35).

## [0.0.4] - 2026-12-05

### Added
- Trava contra exclusão da conta dona (etapa 1.10): a conta de serviço e as contas de `protected_accounts` não podem ser excluídas. A exclusão é abortada no `BeforeUserDeletedEvent` (prioridade 1000), com HTTP 403 na API OCS, falha no `occ user:delete` e erro na interface de usuários; a tentativa vai para a auditoria (`account.deletion_blocked`) e os administradores são notificados.
- Destrava em 2 etapas, só pelo terminal: `occ bimcde:protection:unlock <conta> --reason "<motivo>"` e `occ bimcde:protection:confirm <código>`. A liberação vale por 10 minutos e para uma exclusão (auditoria `account.deletion_allowed`).
- Registro do teste de restauração do backup: `occ bimcde:backup:mark-verified`. O setup check "CDE BIM: backup restoration test" avisa se nunca foi registrado ou se passaram mais de 180 dias.
- Lixeira da obra (etapa 1.10): o que um membro exclui no WIP vai para a lixeira da conta de serviço. Aba "Lixeira da obra" para o administrador da obra (todo o WIP) e o líder de equipe (só a própria equipe). Restauração assíncrona pelo cron, com auditoria (`trash.restore_requested`, `trash.restore_done`, `trash.restore_failed`) e notificação ao solicitante. Restauração nunca sobrescreve: nome existente volta como "nome (restored).ext". Rotas OCS internas `GET` e `POST …/projects/{id}/trash`.
- Setup check de retenção: aviso quando a retenção da lixeira ou das versões da conta dona é `auto`, porque o Nextcloud pode apagar itens de qualquer idade para liberar espaço.
- Guia da conta dona (seção 7) com o que a trava cobre e o que não cobre, destrava, backup e grupo `bimcde-protegidos`; comandos novos em `occ.md`; seção "Lixeira da obra" nos guias do usuário; `docs/test-reports/1.10.md`.

