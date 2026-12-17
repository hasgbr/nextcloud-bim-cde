# PROGRESS — andamento das etapas

Legenda: [ ] pendente · [~] em andamento · [x] concluída · [-] adiada/não se aplica
Cada etapa concluída deve ter relatório em `docs/test-reports/<etapa>.md`.


## FASE 0 — Ambiente e fundação

- [x] 0.1 — Repositório remoto e persistência
- [x] 0.2 — Instância Nextcloud 35.0.3 na VM (instalação nativa)
- [x] 0.3 — Dados de exemplo (seed)
- [x] 0.4 — Pesquisa obrigatória de base (documentar, sem codar)
- [x] 0.5 — Scaffold do app
- [x] 0.6 — Qualidade e testes
- [x] 0.7 — Pipeline de i18n
- [x] 0.8 — CI (GitHub Actions)
- [x] 0.9 — SPIKE: máscara de permissões no storage (prova de conceito) → ADR-001 *(ADR-001 aceito em 2026-12-04)*

## FASE 1 — Obras, equipes, estrutura ISO e permissões

- [x] 1.1 — Banco de dados (migrations + entidades)
- [x] 1.2 — Serviços de domínio (PHP puro, testáveis)
- [x] 1.3 — Criação de obra (camada 1)
- [x] 1.4 — Comandos `occ`
- [x] 1.5 — API REST (OCS) de obras e membros
- [x] 1.6 — Máscara de storage definitiva (somente se ADR-001 = GO)
- [x] 1.7 — Interface: obras, equipes, membros, permissões
- [x] 1.8 — Integração com o app Files
- [x] 1.9 — Eventos, consistência e segurança da fase
- [x] 1.10 — Trava contra exclusão da conta dona e dos arquivos `[N3]` — *adiados: veto de exclusão em massa e veto de mover para fora do WIP (decisão do usuário: adiados); teste destrutivo na conta `cde` só no CI efêmero (`dev/tools/test-cde-deletion.sh`); revisão N3 incorporada (`docs/research/review-1.10.md`)*

- [x] **Release v0.1-alpha** (versão do app 0.1.0), 2026-12-05

## FASE 2 — Visualizadores

- [x] 2.1 — Página do visualizador, CSP e assets
- [x] 2.2 — Carga de IFC e cache de fragments
- [x] 2.3 — Ferramentas do visualizador 3D
- [x] 2.4 — Visualizador PDF e imagens
- [x] 2.5 — Pontos de entrada

- [x] **Revisão N3 e relatório da fase 2** (`docs/test-reports/fase-2.md`, `docs/research/review-fase-2.md`)
- [ ] **Release v0.2** (versão do app 0.2.0): código, relatório e pacote prontos na `main` (58f2962, CI verde). Falta criar a tag `v0.2` e publicar a release (pré-lançamento) para o workflow `Release package` anexar `bimcde-0.2.0.tar.gz`; a criação de tags e releases foi recusada (403) na sessão do agente.

## FASE 3 — Apontamentos (BCF)

- [x] 3.1 — Modelo de dados BCF 3.0
- [x] 3.2 — API **interna** de apontamentos (JSON no formato da BCF-API 3.0, só sessão + CSRF, sem acesso externo)
- [x] 3.3 — UI de apontamentos
- [x] 3.4 — Pontos de vista 3D
- [x] 3.5 — Marcações 2D em PDF
- [x] 3.6 — Exportar `.bcfzip`
- [x] 3.7 — Importar `.bcfzip`

- [x] **Revisão N3 e relatório da fase 3** (`docs/test-reports/fase-3.md`, `docs/research/review-fase-3.md`)
- [ ] **Release v0.3** (versão do app 0.3.0): código, relatório e pacote prontos na `main`. Falta criar a tag `v0.3` e publicar a release (pré-lançamento) para o workflow `Release package` anexar `bimcde-0.3.0.tar.gz`; a criação de tags e releases é recusada (403) na sessão do agente.

## FASE 4 — Notificações

- [x] 4.1 — Barramento de eventos do app
- [x] 4.2 — Notificações (sino)
- [x] 4.3 — Activity + e-mail
- [x] 4.4 — Dashboard e prazos
- [x] Revisão N3 e relatório da fase 4 (`docs/test-reports/fase-4.md`)
- [ ] **Release v0.4** (versão do app 0.4.0): código, relatório e pacote prontos na `main`. Falta criar a tag `v0.4` e publicar a release (pré-lançamento) para o workflow `Release package` anexar `bimcde-0.4.0.tar.gz`; a criação de tags e releases é recusada (403) na sessão do agente.

## FASE 5 — Fluxo ISO 19650 / ABNT PR 1015

- [x] 5.1 — Metadados de contêiner
- [x] 5.2 — Convenção de nomenclatura (ID do contêiner)
- [x] 5.3 — Decisão A: verificar → revisar → aprovar para compartilhamento
- [x] 5.4 — Histórico, auditoria e visualização de metadados
- [x] 5.5 — Decisão B: pacotes de entrega, autorização e aceitação
- [x] 5.6 — Arquivamento e retenção
- [x] 5.7 — Critérios de revisão (19650-4 §7) e verificações automáticas
- [x] 5.8 — Plano de entregas (TIDP/MIDP)
- [x] 5.9 — Troca de metadados (PR 1015 §7)
- [x] 5.10 — Segurança (19650-5) e encerramento de participação
- [x] 5.11 — Verificação de integridade e consistência `[N2→N3]`
- [x] Revisão N3 e relatório da fase 5 (`docs/test-reports/fase-5.md`, `docs/research/review-fase-5.md`, `docs/demo-script.md`)
- [ ] **Release v0.5-beta** (versão do app 0.5.0): código, relatório e pacote prontos na `main`. Falta criar a tag `v0.5-beta` e publicar a release (pré-lançamento) para o workflow `Release package` anexar `bimcde-0.5.0.tar.gz` e o `.sha256`.

## Pós-0.5 — Facilidade de instalação

- [x] I.1 — Instalação assistida: conta de serviço criada ao ativar o app, tela Administração › CDE BIM e `occ bimcde:setup` (ADR-009)

## Pendências pós-0.5 — Reabilitação do app depois de uma atualização do Nextcloud

- [x] P.1 — Reconciliação automática ao reabilitar/atualizar o app. Hoje não há nenhum passo de reparo em `appinfo/info.xml` além do de instalação (`ProvisionServiceAccount`), e `occ bimcde:repair` ignora obras legadas (`mode=legacy`). Quando o Nextcloud desabilita o app (`max-version=35`), a máscara de storage some (fail-open, R-11) e o que acontece no intervalo não passa pela auditoria nem pela sincronização de grupos. Escopo a definir:
  - passo de reparo `post-migration` (ou ao habilitar o app) que rode, sem intervenção, `consistency:check`, `access:check`, `integrity:verify` e o reparo das obras ISO, e registre na auditoria a janela em que o app ficou desabilitado;
  - obras legadas: detectar compartilhamentos cujas permissões divergem das regras da máscara (edição feita no intervalo), listar para revisão e religar a máscara só se ela já estava ligada;
  - aviso ao administrador (setup check/notificação) quando o app volta de uma desabilitação, com o resumo do que foi encontrado;
  - teste de integração: desabilitar o app, alterar usuários, grupos e arquivos, reabilitar e conferir o resultado.

- [x] P.2 — Plano B automático quando já existe um usuário `cde` que não é do app. Hoje `ProvisionServiceAccount` não toca em conta existente e a instalação fica dependendo de o administrador adotá-la à mão (`occ bimcde:setup --adopt-account`), o que tira a senha e bloqueia o login de uma conta que pode ser de uma pessoa. A chave de configuração `service_account` (`ServiceAccount::uid()`) já permite outro uid. Escopo a definir:
  - se o uid padrão já existe e não foi criado pelo app (`provisioned_account`), escolher sozinho um uid livre (por exemplo `cde-bim`, `cde-bim-2`…), gravá-lo em `service_account`, criar e proteger a conta nova, sem tocar na existente;
  - registrar o uid escolhido e o motivo na auditoria e na saída da instalação, e mostrar na tela Administração › CDE BIM, com a opção de adotar a conta existente se o administrador preferir;
  - respeitar `auto_provision=0` e um uid já configurado pelo administrador (nunca trocar sozinho depois de haver obras);
  - testes: instalação com `cde` ocupado por usuário comum, com o uid alternativo também ocupado e com reinstalação (idempotência).

## FASE 6 — (ADIADA, fora do escopo da v1) Integrações externas via API

- [-] 6.1 — Foundation API 1.1 + OAuth2 (futuro) — adiada (sem API externa na v1)
- [-] 6.2 — BCF-API 3.0 completa (futuro) — adiada (sem API externa na v1)
- [-] 6.3 — Documents API 1.0 (futuro) — adiada (sem API externa na v1)

## FASE 7 — Endurecimento e publicação

- [x] 7.1 — Desempenho e robustez
- [x] 7.2 — Segurança
- [x] 7.3 — Atualização e compatibilidade
- [x] 7.4 — Documentação final
- [ ] 7.5 — App Store (preparação pronta em `docs/appstore.md`; certificado emitido e app registrado na loja; versão do primeiro envio `0.5.1-beta.1` publicada; `0.6.0-beta.1` em preparação, falta assinar e enviar, que só o dono do app faz)

## Pendências pós-0.5 — Compatibilidade com PHP 8.5

- [ ] P.3 — Testar o app no PHP 8.5 (e 8.4). O `info.xml` aceita PHP 8.3 a 8.5, mas o CI (`unit.yml`, `lint.yml`, `integration.yml`) só roda no 8.3. Na primeira ativação em produção (Nextcloud 35, PHP 8.5-FPM) os workers do PHP-FPM morreram em série com SIGSEGV. A causa não foi confirmada: a revisão do código não achou extensão nativa, FFI, preload nem recursão, então a suspeita é OPcache/JIT inconsistente depois de copiar os arquivos com o FPM rodando, ou bug do PHP 8.5.
  - matriz de PHP (8.3, 8.4, 8.5) nos workflows de testes unitários, lint e integração;
  - documentar na instalação manual (guia do administrador) que é preciso reiniciar o PHP-FPM depois de copiar ou atualizar os arquivos do app, e ativar com o modo de manutenção ligado;
  - se os travamentos voltarem, obter o backtrace do core (`coredumpctl gdb php-fpm8.5`) e testar com `opcache.jit=off`.

## Pendências pós-0.5 — Apontamentos e visualizador

- [ ] P.4 — Exportar relatório de apontamentos (issues) com filtros em PDF. Hoje os apontamentos só podem ser consultados na tela e exportados como BCF; falta um relatório legível para reuniões e entrega. Escopo a definir:
  - filtros: status, prioridade, tipo, responsável, autor, etiquetas, período (criação e prazo) e disciplina/pavimento quando houver; o PDF deve refletir exatamente o filtro aplicado na lista;
  - conteúdo: cabeçalho da obra (sem dados pessoais além do necessário), resumo com contagens por status e prioridade, e uma ficha por apontamento com título, descrição, responsável, datas, comentários e miniatura do viewpoint (captura do BCF);
  - geração no servidor (biblioteca PHP já aceita pelas regras de dependências, ou HTML para PDF), respeitando as permissões do usuário: só entram apontamentos que ele pode ver, e a exportação vai para a auditoria;
  - limites de tamanho e paginação para obras grandes (exportar em segundo plano quando passar de N apontamentos);
  - testes: filtro vazio, filtro combinado, usuário sem acesso a parte dos apontamentos e PDF com imagens ausentes.

- [ ] P.5 — Sobrepor PDFs (pranchas 2D) ao modelo IFC no visualizador, de forma parecida com o que o Dalux faz. Hoje o visualizador mostra só o modelo 3D; a equipe quer conferir o modelo contra as pranchas. Escopo a definir:
  - carregar um PDF da obra (por exemplo, uma prancha da pasta de documentos) como camada sobre o modelo, escolhendo a página;
  - alinhamento: calibrar escala e posição por dois ou mais pontos de referência (ponto no PDF ↔ ponto no modelo), com rotação, e salvar a calibração por prancha e por pavimento;
  - controles: opacidade, mostrar/ocultar, travar a calibração e escolher o pavimento ou plano de corte onde a prancha aparece;
  - renderização do PDF no navegador (pdf.js ou equivalente) como textura no plano, sem enviar o arquivo a serviços externos; respeitar as permissões do arquivo;
  - requisitos do Henrique: dar escala, mover, girar e marcar o ponto de referência; a calibração deve ficar salva (por obra, prancha e página) para nunca ser refeita; seguir o fluxo do manual do Dalux, que funciona muito bem;
  - recorte (crop) do PDF na visualização conjunta com o modelo, para eliminar a moldura da prancha, o carimbo etc. quando o usuário quiser; o recorte também fica salvo;
  - decisão de projeto a registrar em ADR (formato da calibração e do recorte, onde salvar, desempenho com PDFs grandes);
  - testes: calibração e recorte salvos e restaurados, PDF de várias páginas, usuário sem acesso ao PDF.

- [ ] P.6 — Visualizador de PDF 2D com apontamentos e medição. Depende do visualizador de P.5 (pode compartilhar a camada de PDF). Escopo a definir:
  - criar apontamentos (issues) diretamente sobre a visualização do PDF, com posição na página, comentários e vínculo com a prancha/página; precisa conviver com o BCF (viewpoint 2D) ou definir extensão própria em ADR;
  - medir sobre o PDF (distância, área, ângulo) usando a escala calibrada, com snap a pontos, extremidades e interseções dos vetores do PDF, como no Dalux;
  - o apontamento deve poder guardar uma medida, flecha, anotação ou marcação semelhante, desenhada sobre o PDF e vinculada ao issue; essas marcações ficam armazenadas no apontamento, nunca no arquivo, que não pode ser alterado;
  - permissões e auditoria iguais às dos apontamentos do modelo 3D;
  - testes: medida com escala calibrada, snap, apontamento criado e reaberto na mesma posição, anotação salva no issue com o PDF original intacto (hash igual).

- [ ] P.7 — Visualizador DWG e DXF com os mesmos recursos do PDF (sobreposição ao modelo com escala, mover, girar, ponto de referência e recorte salvos; apontamentos; medição e snap). Escopo a definir:
  - leitura de DXF e DWG no navegador ou no servidor (avaliar bibliotecas e licenças; DWG é formato fechado, avaliar conversão para DXF ou SVG/PDF), sem enviar arquivos a serviços externos;
  - arquivos corrompidos: projetistas costumam entregar DWG que só abrem no AutoCAD depois de rodar o comando AUDIT (resposta Y) duas vezes. O app deve detectar erros de estrutura, tentar recuperar o que for possível (equivalente ao AUDIT/RECOVER), avisar o usuário sobre o que foi descartado e nunca alterar o arquivo original (a versão corrigida é uma cópia derivada);
  - fluxo abrangente de verificação e correção, no espírito do AUDIT do AutoCAD (não uma lista fixa de defeitos): uma etapa de verificação que percorre o arquivo inteiro (cabeçalho, tabelas, entidades, blocos e objetos) e lista tudo o que está inconsistente, e uma etapa de correção que aplica reparos conhecidos, repete a verificação até chegar a 0 erros e gera um relatório do que foi corrigido, descartado ou não recuperável; o original nunca é alterado, a versão corrigida é uma cópia derivada;
  - famílias de verificação a cobrir (extensível, uma regra por tipo de erro): contador de handles abaixo do maior handle em uso; referências quebradas (dono, dicionários, estilo de plotagem das camadas); valores fora do intervalo (cor de camada, por exemplo); entidades sem objeto de apoio (hachura associativa sem contorno); estruturas incompletas ou truncadas; e leitura tolerante, que segue adiante em vez de falhar no primeiro erro;
  - caso de teste inicial (arquivo real de um projetista, guardado fora do Git; no repositório entra só uma versão sintética ou anonimizada reproduzindo os mesmos defeitos): um DXF AC1015 com handle seed baixo, estilo de plotagem inválido em todas as camadas, cor de camada fora do intervalo, hachuras associativas sem contorno e dois dicionários com entradas órfãs. O AUDIT do AutoCAD acusou 231 erros na primeira passada e 0 na segunda; o critério de aceite é a nossa verificação achar os mesmos defeitos, corrigi-los e fechar com 0 erros na segunda passada;
  - o Henrique fornecerá outros arquivos com problema para ampliar os casos de teste; eles não vão para o repositório público (só versões anonimizadas ou sintéticas, conforme AGENTS.md §0.5), e ficam guardados fora do Git;
  - testes: DXF válido, DXF/DWG corrompido com recuperação, arquivo irrecuperável com mensagem clara.

- [ ] P.8 — Smart views no visualizador, compatíveis com o formato do BIMcollab Zoom (arquivo `.bcsv`). Hoje o visualizador não tem filtros e coloração por regras; a equipe quer reaproveitar os conjuntos de smart views que já existem (inclusive os de validação de IDM) e poder levar os seus para outros programas. Escopo a definir:
  - formato `.bcsv` (observado em dois conjuntos de exemplo, guardados fora do Git): XML com cabeçalho `bimcollabsmartviewfile` (versão 6) e `SMARTVIEWSETS` > `SMARTVIEWSET` > `SMARTVIEW`, cada um com título, descrição, GUID, criador e datas, e uma lista de `RULE`. Cada regra tem `IFCTYPE` (classe IFC ou `Any`), `PROPERTY` (nome, conjunto de propriedades, tipo, tipo de valor e unidade), `CONDITION` (tipo e valor ou estado) e `ACTION`. Há também um bloco `INFORMATIONTAKEOFF` (extração de quantitativos) por smart view;
  - vocabulário visto nos exemplos: ações `Add`, `Remove`, `RemoveOthers`, `SetColored`, `AddSetColored`, `SetTransparent`, `AddSetTransparent`, `SetOpaque` e `SetAutoColored` (coloração automática por valor); condições `Is`, `IsNot`, `Equals`, `NotEquals`, `Less`, `LessEqual`, `GreaterEqual`, `StringIsDefined`, `StringIsNotDefined`, `BooleanTrue`, `BooleanFalse`, `BooleanIsDefined`, `BooleanIsNotDefined` e `Or`; valores de texto, número (com unidade) e booleano; propriedades de resumo, de localização e do projeto;
  - importar e exportar `.bcsv` sem perda, preservando o que o app ainda não executa (campos e ações desconhecidos são mantidos e sinalizados, nunca descartados em silêncio); a documentação oficial do BIMcollab Zoom e os conjuntos baixáveis de exemplo servem de referência, sem copiar o conteúdo deles para o repositório público;
  - motor de regras no visualizador: aplicar as regras em ordem sobre os elementos do IFC (mostrar, ocultar, colorir, transparência, coloração automática), com a legenda do que foi aplicado e contagem de elementos por regra;
  - editor de smart views na interface (conjuntos, regras, condições e ações) com os componentes `@nextcloud/vue`, conforme `docs/ui-style.md`;
  - armazenamento por obra, com escopo pessoal ou compartilhado com a equipe, respeitando as permissões e registrando criação e alteração na auditoria;
  - usos previstos: validação visual de informação do modelo contra o IDM, filtros recorrentes por disciplina e coloração por status; a integração com P.4 (relatório) e com os apontamentos fica para depois;
  - decisão a registrar em ADR: modelo interno de regras (próprio, com conversão de e para `.bcsv`) e o que fazer com a extração de quantitativos;
  - testes: importar e exportar os dois conjuntos de exemplo (versões sintéticas no repositório) e conferir que o resultado é equivalente, cada condição e ação com um caso, e regra com ação desconhecida preservada.
