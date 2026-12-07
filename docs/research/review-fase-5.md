# Revisão N3 — fase 5 (etapas 5.1–5.11)

Escopo: o estado da `main` em `05f42f5` (etapas 5.1–5.11 já mergeadas): `lib/Workflow/*`, os serviços do fluxo
(revisão, pacotes, arquivamento, encerramento, checklist, entregas, metadados, histórico, auditoria, integridade,
nomenclatura), `lib/Audit/*`, `lib/Spreadsheet/*`, `lib/Pdf/SimplePdf.php`, `lib/Ifc/StepHeader.php`, os
controllers correspondentes, os jobs, as migrations `Version0005xx` e as telas em `src/`. Revisão **só de leitura**,
feita em 2026-12-07 pela leitura do código e dos fluxos de ponta a ponta. A suíte do servidor **não** foi rodada
(a instância de dev é compartilhada). Só rodou `python3 dev/tools/l10n.py check`, que é somente leitura: `ok`.
"Confirmado" quer dizer que o caminho foi seguido no código. "Hipótese" quer dizer que depende de uma condição que
não foi reproduzida.

## Veredito

**Não etiquetar v0.5-beta sem F1, F2 e R1.**

- **F1:** quando a aprovação é retomada depois de o arquivo compartilhado já ter sido trocado, o pedido pode voltar
  a `pending`. Se o líder então rejeita, fica em `01_COMPARTILHADO` um conteúdo que **não foi aprovado**, e o
  contêiner aponta para um arquivo que já não existe.
- **F2:** o mesmo defeito na aceitação de pacotes. A verificação prévia de uma retomada pode devolver a `authorized`
  um pacote **já publicado em parte**. O leitor passa a ver em `02_PUBLICADO` um conteúdo sem aceitação.
- **R1:** a arrumação do release. `info.xml` ainda está em `0.4.0`, e sem subir a versão as migrations `0005xx` e
  os jobs novos não rodam numa atualização. Faltam também o `docs/demo-script.md`, exigido pelo aceite do plano, e o
  relatório `docs/test-reports/fase-5.md`.

F1 e F2 exigem uma queda (ou um tempo limite) no meio da troca e, além disso, uma condição que mude até a retomada.
São raros, mas atingem exatamente a promessa central do fluxo: o que está em C/P foi decidido. A correção é pequena
e tem a mesma forma nos dois casos.

**Recomendado antes da etiqueta, mas pode ficar para a 0.5.1:**

- F3: a reserva do pedido de revisão não é renovada. É o mesmo defeito H4 da revisão 5.5, que foi corrigido só nos
  pacotes.
- F4: o encerramento da obra ignora pedidos em `freezing`.

Os demais achados podem ficar para a 0.5.1.

Não foram encontrados IDOR entre obras, XSS, SQL concatenado nem injeção de fórmula nas exportações. A matriz de
papéis das rotas bate com o plano (detalhes em "Verificado e correto").

## Achados

| ID | Gravidade | Arquivo:linha | Descrição | Cenário / reprodução | Correção sugerida |
|---|---|---|---|---|---|
| F1 | **alta** (impede a etiqueta) | `lib/Service/ReviewService.php:454-466`, `:500-504`, `:525-527`, `:1065-1067` | Em `performApprove`, `$destructive` começa `false` em **toda** execução. As pré-condições (`assertWorkflow`, o aprovador ainda é líder, o contêiner não está arquivado nem num pacote) são conferidas **antes** de reconhecer que uma execução anterior já fez a troca. Se uma delas falha na retomada, `fail(..., PENDING)` devolve o pedido a `pending`, embora o arquivo antigo já tenha sido apagado e o novo esteja no lugar. É bug confirmado na leitura; o gatilho exige uma queda. | (1) Aprovação acima de 50 MB vai para o job. (2) O processo cai depois de `existing->delete()` e `move()` (linhas 501-504) e antes de `commitApproval`. (3) O aprovador tem a participação encerrada (ou deixa de ser `team_lead`) antes da retomada (mais de 30 min). (4) `ReviewRecoveryJob` falha em `:458`, e o pedido volta a `pending`. (5) Outro líder rejeita: `close()` grava `rejected` e descarta o staging. Resultado: `01_COMPARTILHADO/<EQ>/<ID>.<ext>` tem o conteúdo rejeitado, `fileid_shared` aponta para o arquivo apagado e todas as equipes veem o arquivo novo como se fosse a revisão vigente. A integridade (5.11) acusa `missing` e `orphan`. | No começo de `performApprove`, **antes** das pré-condições, reconhecer o estado já trocado: o arquivo com o nome definitivo tem o `sha256` do pedido e um id diferente de `fileid_shared`. Nesse caso, só falta gravar. Melhor ainda: persistir um marcador da fase destrutiva no pedido (por exemplo, `swapped_at` ou `error='swapped'`, gravado antes de `existing->delete()`) e nunca voltar a `pending` com ele presente. Nesse caso o pedido só pode terminar em `approved`; se o aprovador saiu, gravar a decisão em nome dele, porque a decisão já tinha sido tomada. |
| F2 | **alta** (impede a etiqueta) | `lib/Service/PackageService.php:596-600`, `:638-642`, `:673-677`, `:739-746`, `:830-842` | `process()` roda `preflight()` a **cada** execução, e uma recusa leva a `revert()` → `authorized`. A docstring diz que isso acontece "antes de tocar em qualquer arquivo", mas numa retomada os itens já podem ter sido trocados em `place()`. Pelo menos três condições recusam a retomada: o aceitante deixou de ser `appointing` (`:640`), o arquivo compartilhado de um item ainda não trocado diverge do registrado (`:674`) ou uma pasta de equipe some. É bug confirmado na leitura; o gatilho exige uma queda. | Pacote com 2 itens no job. O item 1 é trocado: o P anterior foi apagado e o novo está em `02_PUBLICADO`. O processo cai. O aceitante perde o papel `appointing`. Na retomada, `preflight` recusa e o pacote volta a `authorized`, com as vagas mantidas. A parte requerente rejeita (`releaseSlots`). Resultado: o item 1 em `02_PUBLICADO` é a revisão C nunca aceita, `fileid_published` aponta para o arquivo apagado e `leitor1` vê o novo arquivo como publicado, que tem valor contratual. | Em `preflight`, se algum item já está `placed` (o primeiro `if` de `:665`), a recusa não pode reverter: chamar `fail()` (o pacote continua `accepting`, e a recuperação ou um administrador conclui). Para a regra do aceitante, gravar a decisão em nome de quem aceitou, como em F1. Documentar em `docs/packages.md` que, depois da primeira troca, a publicação só termina em `accepted`. |
| F3 | média | `lib/Service/ReviewService.php:355-357`, `:374-386`, `:403-405`, `:489-492`; compare com `PackageService.php:702-708` | A reserva de `process()` (`ReviewMapper::lease`) é tomada só no começo e **nunca renovada nem conferida**. Uma cópia que dure mais que `review_stuck_minutes` (padrão 30, mínimo 5) deixa o `ReviewRecoveryJob` (a cada 10 min) iniciar uma segunda execução **ao mesmo tempo**. É o H4 da revisão 5.5, corrigido apenas em `PackageService` (token por item e `LeaseLostException`). É hipótese: exige uma cópia longa. | **Congelamento:** a execução 2 apaga `_STAGING/<id>` (`:403-405`) enquanto a 1 ainda escreve. A 1 grava `pending` com o seu SHA. A 2 falha no `claim` e, no `catch`, **apaga o staging** (`:433`), de modo que o pedido fica `pending` sem conteúdo. **Aprovação:** a 2 apaga o `tmp` que a 1 está escrevendo (`:491`), e o `catch` de `FileCopier::copy` da 1 apaga, pelo caminho, o arquivo da 2. Uma das duas pode chegar à troca enquanto a outra devolve o pedido a `pending`, o que leva ao estado de F1. Afeta justamente arquivos de vários GB em armazenamento lento, o cenário de R-05. | Reproduzir em `ReviewMapper` o que `PackageMapper` faz: `lease()` devolve o token, que é renovado a cada passo longo (depois de cada cópia e de cada hash) e conferido antes de `existing->delete()`. `markFailed` e `claim` ficam condicionados ao token. Opcionalmente, renovar a cada N blocos dentro de `FileCopier`. |
| F4 | média | `lib/Service/ProjectClosureService.php:179`; `lib/Service/ReviewService.php:390-438` | `blockers()` conta só os pedidos em `pending`/`approving`. Um pedido em **`freezing`** (arquivo acima de 50 MB, esperando o job) não impede o encerramento, e `freeze()` não chama `assertWorkflow`. O job roda depois do encerramento, copia para `_STAGING` e deixa o pedido em `pending` numa obra fechada. Ali ninguém consegue decidir nem cancelar (todas as ações chamam `assertWorkflow`), e a vaga do contêiner fica ocupada para sempre. Confirmado na leitura. | Envio de 60 MB → `freezing`; o administrador encerra a obra antes do cron. O relatório final lista o contêiner sem a revisão, e o pedido fica `pending` para sempre. | Incluir `freezing` em `blockers()` (usar `Machine::openStatuses()`). Em `freeze()`, chamar `assertWorkflow` e, se a obra estiver encerrada, ir para `failed`. |
| F5 | baixa | `lib/Service/DeliverableService.php:99`, `:129`, `:149`, `:214`, `:515` | Nenhuma operação do plano de entregas confere `Project::STATUS_ACTIVE`. Depois do encerramento, que deveria deixar a obra só leitura para todos (5.6), administrador, `lead` e líderes ainda criam, alteram, excluem e importam entregáveis. O mesmo vale para os ajustes de administração (`NamingService::save`, checklist, classificação, retenção), o que é mais defensável. | Encerrar a obra e fazer `POST …/deliverables`: 201. | Recusar com 409 ("A obra está encerrada") em `create`/`update`/`delete`/`import`. Decidir e documentar quais configurações ainda podem mudar numa obra encerrada. |
| F6 | baixa | `lib/Service/MetadataExchangeService.php:133-205`, `:242-248`, `:260-296` | A importação de metadados (a) altera contêineres **arquivados** (`suitabilityApplies` trata `Archived` explicitamente), embora o ISO-09 diga que arquivado é somente leitura; (b) altera contêineres com pedido ou pacote em andamento: a aprovação sobrescreve com o proposto, o que está documentado em 5.9, e o pacote já autorizado passa a ter outra adequação; (c) muda título e adequação de C/P sem linha no histórico imutável, e a auditoria `metadata.imported` não guarda o valor anterior nem o novo. | Importar um CSV que troca a adequação de um contêiner `archived`: `applied=true`. | Recusar linhas de contêineres arquivados e com pedido ou pacote aberto (erro por linha). Gravar `from`/`to` por campo na auditoria (com teto), ou uma linha `metadata_changed` em `container_revisions`. |
| F7 | baixa | `lib/Service/ContainerHistoryService.php:96-160` | A linha do tempo devolve **todas** as linhas do contêiner a quem pode vê-lo: os `submitted`, `rejected` e `cancelled` do WIP, com motivo, alterações pedidas, ator e `sha256` de cada envio. Quando o contêiner fica compartilhado, as outras equipes leem as rejeições internas; quando fica publicado, o **leitor** também. O ISO-05 pede que o trabalho em andamento não seja visível fora da equipe. A 5.4 decidiu "mesma visibilidade da lista", mas não tratou das linhas do WIP. | `ele1` (outra equipe) abre a aba CDE de `ARQ-…` compartilhado e vê o comentário do líder de ARQ rejeitando a versão 3. | Para quem não é da equipe dona nem administrador, `lead` ou `appointing`, filtrar as linhas com `state=wip` (ou ao menos omitir `comment`, `changes` e `sha256` delas). |
| F8 | baixa (hipótese) | `lib/Service/ArchiveService.php` (`archiveContainer`, conferência de pedido aberto e `commitArchive`) | O arquivamento confere "sem pedido nem pacote aberto" **antes** de mover os arquivos, sem trava. O `claimState(from, archived)` só compara o estado. Uma aprovação que comece e termine durante o `plan()` (que lê SHA de arquivos grandes) mantém o estado `shared`, e por isso o `claimState` passa: o arquivamento move a revisão **antiga** e marca o contêiner como arquivado, enquanto a revisão nova continua em `01_COMPARTILHADO`. | É uma janela estreita: enviar, congelar e aprovar enquanto o administrador arquiva um contêiner grande. | Reservar o contêiner antes de mexer em arquivos (por exemplo, `claimState(from, 'archiving')`, ou conferir `shared_rev`/`fileid_shared` no `claimState` final) e reconferir o pedido aberto dentro da transação. |
| F9 | baixa | `lib/Service/DeliverableService.php:277`, `:310-333` | `$counts[…]++` usa uma variável **nunca inicializada** (código morto): cada linha da importação gera dois *warnings* no log. Além disso, `apply()` não usa transação: uma falha do banco no meio (por exemplo, chave duplicada numa corrida) deixa a importação **parcial**, contra o "tudo ou nada" documentado. | Qualquer importação: `Undefined variable $counts` no `nextcloud.log`. | Remover `$counts`. Envolver `apply()` em `beginTransaction`/`commit`, como em `MetadataExchangeService::apply`. |
| F10 | baixa | `lib/Notification/DeliveryPlanner.php:57-62` | Não há aviso de **pacote enviado**: o `lead` não é avisado de que há um pacote esperando autorização, e a etapa só aparece se ele abrir a aba. Quando o `lead` rejeita, o aviso vai só para os `lead` (o ator é excluído), e o líder de equipe que montou o pacote não fica sabendo. | Líder de ARQ envia um pacote: nenhum sino. O `lead` rejeita: o líder de ARQ não recebe nada. | Evento `PackageSubmitted` → `lead`. `PackageRejected` → também `created_by`/`submitted_by`. |
| F11 | baixa | `src/services/stateFormatter.ts` (só os testes o importam); plano §5.1 e R-26 | As mitigações de R-26 não existem e o desvio não está documentado: não há o equivalente no outro idioma (tooltip "C02 = S02") nem busca que aceite as duas formas. O `stateFormatter.ts` não é usado pela interface, porque os códigos vêm prontos do servidor. | — | Implementar o tooltip (o servidor pode mandar `codeAlt` no idioma oposto) ou registrar o adiamento em `docs/container-model.md` e no PLANO. Remover o TS morto ou usá-lo. |
| F12 | informativo | `lib/Service/ReviewService.php:742`, `:1039-1043`; `lib/Service/PackageService.php:913`, `:1254-1262`; `docs/workflow.md:66,74`; plano §5.1 | `document_language` **não tem como ser definido** (nenhum código grava o campo): o idioma dos documentos é sempre o do modelo, e não "o de quem criou". A opção "a exportação permite escolher outro idioma" também não existe. A documentação fala em mudar `document_language` e em caminho de arquivamento "gravado na hora", mas o código **recalcula** o caminho com o idioma atual (`archivedFile`, `archivedPublishedFile`). Se o campo for mudado pelo banco, os links das revisões arquivadas antigas somem. | — | Gravar o caminho (ou o código) da pasta de arquivamento na linha `container_revisions` correspondente, ou documentar que o idioma é fixo pelo modelo e corrigir `workflow.md`. |
| F13 | informativo | `lib/Service/DeliverableService.php:185` | A exportação TIDP/MIDP usa o idioma de **quem exporta** (isso está documentado em `deliverables.md:40`), ao contrário da regra "documentos oficiais no idioma da obra", seguida pelo registro de metadados e pelo transmittal. | — | Alinhar com `MetadataExchangeService::documentLanguage`, ou justificar a exceção no plano. |
| F14 | informativo | `lib/Service/ReviewChecklistService.php:189` | A conferência do esquema IFC só roda para a extensão `ifc`. Numa obra que restringe esquemas, um `.ifczip` ou `.ifcxml` passa sem conferência e sem bloqueio. | — | Bloquear (ou marcar como "não verificável") as extensões IFC que não são lidas quando há restrição de esquema. |
| F15 | informativo | `lib/Service/IntegrityService.php:183-194`; `docs/integrity.md:39` | O adiamento de contêiner "ocupado" (`inFlight` ou `updated_at` dentro da graça) **não tem limite**. A documentação diz "no máximo duas execuções seguidas", mas isso vale só para o adiamento por arquivo. Um pedido preso em `approving` (F1/F3) ou um pacote preso em `accepting` impede a verificação das cópias vigentes daquele contêiner para sempre. | — | Aplicar `MAX_DEFERRALS` também ao `busy`, ou ao menos conferir existência e tamanho, e corrigir a documentação. |
| F16 | informativo | `lib/Spreadsheet/Xlsx.php` (`xml()`, `part()`) | O filtro `<!DOCTYPE|ENTITY` é uma regex sobre os bytes, e um XML em UTF-16 escapa dela. Ainda assim é seguro, porque o libxml do PHP 8 não carrega entidades externas sem `LIBXML_NOENT` e tem proteção contra expansão. Um XLSX de 4 MB pode descomprimir até 4 partes de 20 MB em DOM (algumas centenas de MB de memória) por requisição; isso é limitado pelo papel e pela taxa de requisições. | — | Converter para UTF-8 antes do filtro, ou recusar partes que não começam com `<?xml` em UTF-8. Ler `sheet1.xml` com `XMLReader` (streaming). |
| F17 | informativo (hipótese) | `ReviewService::discard`, `:491`, `:502`; `PackageService.php:722`, `:741` | As exclusões feitas pela conta de serviço (staging descartado, temporários, o C/P anterior já arquivado) passam pela lixeira da conta, se `files_trashbin` estiver ativo. Cada aprovação deixa uma cópia inteira na lixeira por cerca de 30 dias, o que dobra o uso de disco de obras com arquivos grandes. | — | Documentar no guia do administrador (o espaço da lixeira da conta de serviço) ou excluir sem lixeira o que já tem cópia verificada. |
| F18 | informativo | `lib/Service/ReviewService.php:244-246` | `review.self_approved` é gravado **antes** de a aprovação terminar: fica na trilha mesmo se a cópia falhar e se repete a cada nova tentativa. | — | Gravar dentro de `commitApproval`, junto com `review.approved`, com `self: true`. |

### R1 — arrumação do release (impede a etiqueta)

- `appinfo/info.xml:31` ainda diz `0.4.0`, e `CHANGELOG.md` está em `[Unreleased]`. O Nextcloud só roda as migrations
  `Version000500…000510` e registra os jobs novos (`ReviewRecoveryJob`, `IntegrityJob`) se a versão subir. O
  precedente é a fase 4, cuja versão subiu no fechamento (`e574e23`). Subir para `0.5.0` e fechar o CHANGELOG.
- `docs/demo-script.md` não existe. O aceite da 5.11 ("Aceite + release v0.5-beta") exige o roteiro da demonstração
  ponta a ponta.
- `docs/test-reports/fase-5.md` ainda não existe. Ele deve trazer a suíte completa e o `gitleaks detect` no
  histórico, conforme o §0.5.

### Testes (lacunas e fragilidades)

| ID | Gravidade | Onde | Observação |
|---|---|---|---|
| T1 | alta | `tests/Server/Api/ReviewApiTest.php` (`testAJobThatDiesAfterTheCopyOnlyNeedsTheRecord`, `testAnInterruptedSwapIsFinishedWithoutLosingTheArchive`) | As retomadas são testadas só com as pré-condições intactas. Falta: troca feita, queda, aprovador removido (ou deixa de ser líder) e retomada. O resultado esperado é `approved`, ou `approving` com erro, mas nunca `pending` (F1). |
| T2 | alta | `tests/Server/Api/PackageApiTest.php` | Não há teste de queda **no meio** de `place()` (um item trocado, outro não) seguida de retomada, nem com o aceitante removido entre as duas (F2). Também não há teste da perda da reserva (`LeaseLostException`): "lease" não aparece nos testes de pacote. |
| T3 | média | `ReviewApiTest::testTwoRunnersCannotTakeTheSameRequest` | Cobre só duas execuções que **começam juntas**. Falta a reserva vencida durante uma cópia longa: simular com `review_stuck_minutes` mínimo e um `touched_at` antigo no meio de `process()` (F3). |
| T4 | média | `tests/Server/Api/ArchiveApiTest.php` | Falta o encerramento com um pedido em `freezing` (F4) e a escrita no plano de entregas depois do encerramento (F5). `testAClosedProjectIsReadOnlyForEveryone` só olha o WebDAV. |
| T5 | baixa | `tests/Server/Api/MetadataApiTest.php` | Falta a importação sobre um contêiner arquivado e sobre um com pacote autorizado (F6). |
| T6 | baixa | `tests/Server/Api/ContainerHistoryApiTest.php` | Falta conferir **o que** outra equipe e o leitor recebem na linha do tempo (linhas e comentários do WIP, F7). Hoje só se confere se recebem ou não. |
| T7 | baixa | `tests/Server/Api/IntegrityTest.php` | Falta o contêiner preso em `approving` por mais de duas execuções (F15) e a extensão `.ifczip` com esquema restrito (F14, em `ReviewChecklistApiTest`). |
| T8 | informativo | `docs/test-reports/5.3.md:29` | O limite de envios por hora e o CSRF não têm teste automático. Isso é aceitável, porque é do framework, mas vale um teste de fumaça que confirme que os atributos estão nas rotas (reflexão). |

### Documentação que não bate com o código

- `docs/workflow.md:66,74`: o caminho de arquivamento "gravado na hora" e a mudança de `document_language` não existem
  (F12).
- `docs/integrity.md:39`: "no máximo duas execuções seguidas" não vale para o adiamento por contêiner (F15).
- A docstring de `PackageService::process` (`:566-579`) e `docs/packages.md:38-39` dizem que a verificação prévia
  roda "antes de tocar em qualquer arquivo". Numa retomada isso é falso (F2).
- Plano §5.1/R-26: tooltip e busca nas duas formas ausentes, sem registro de adiamento (F11).
- `docs/archive.md`: "bloqueado por revisões e pacotes pendentes" não inclui `freezing` (F4).

## Verificado e correto

- **Autorização por rota.** Todas as rotas da fase usam `#[NoAdminRequired]` com sessão e CSRF (nenhum
  `#[NoCSRFRequired]`) e chamam `assertMember` antes de qualquer outra coisa (403 igual para obra inexistente). O
  papel é conferido no serviço:
  - enviar: equipe dona, resolvida pelo `fileId` via `getUserFolder($uid)->getFirstNodeById` e a área `wip`;
  - aprovar, rejeitar e retirar: `team_lead` da equipe do pedido;
  - cancelar: quem enviou (ainda na equipe) ou o líder;
  - conteúdo congelado: só a equipe;
  - pacote: o `team_lead` monta e envia só contêineres da própria equipe; `lead` autoriza; `appointing` aceita; a
    rejeição exige o papel da fase;
  - arquivar, encerrar, configurar, importar metadados, auditoria e integridade: `admin`; retenção: `admin`/`lead`;
  - entregas: o leitor não lê; o líder edita a própria equipe.

  Os ids vindos do cliente (pedido, pacote, contêiner, membro, entregável) são sempre conferidos contra a obra da
  rota. Não há IDOR entre obras. Membro encerrado e conta removida perdem os papéis (`getRoles`/`teamsOf`), e as
  execuções em segundo plano reconferem o aprovador e o aceitante.
- **Arquivos.** Os nomes de destino vêm do ID do contêiner, validado pela convenção (conjuntos de caracteres
  fechados, sem `/`, `.` ou `..`) e mais a extensão. As pastas de equipe vêm do banco. Não há caminho do cliente em
  cópias e nenhum *path traversal*. O download usa `rawurlencode` no `Content-Disposition` e `nosniff`.
- **XSS.** Nenhum `v-html`/`innerHTML` em `src/` (a busca só achou um teste). Motivos, comentários, títulos e
  alterações pedidas são interpolados pelo Vue. O PDF escapa `\`, `(` e `)` e remove caracteres de controle.
- **Injeção de fórmula.** `Csv::field` prefixa `'` em `= + - @ \t \r`. O XLSX grava só `inlineStr`, nunca fórmula.
  A leitura desfaz o prefixo (ida e volta testada). O relatório de participação também passa por `Csv::write`.
- **Planilhas importadas.** Os limites de 4 MB, 200 entradas, 20 MB por parte (`getFromName` com teto, contra zip
  bomb), 5001 linhas, 40 colunas e 200 mil *shared strings* funcionam. O caminho da planilha dentro do zip é
  restrito a `xl/`. `LIBXML_NONET` está ativo e não há `NOENT`. A importação tem limite por usuário (30/h) e a
  simulação vem antes da aplicação.
- **SQL.** Só QueryBuilder com parâmetros nomeados. `IN` com listas vazias é tratado (`findByProject` devolve `[]`).
- **Cópias.** `FileCopier` calcula o SHA-256 em *stream* e relê o destino. Toda substituição em C/P é precedida por
  uma cópia arquivada conferida contra o SHA **registrado** (adulteração bloqueia e audita). A troca usa um nome
  provisório conferido e só apaga o arquivo que é a revisão registrada (`testAFileThatIsNotTheRegisteredRevisionIsNeverDeleted`).
  O arquivamento move por renomeação, com compensação. O encerramento só **copia** o WIP, com conferência. Nenhum
  arquivo de usuário (WIP) é apagado pelo fluxo.
- **Concorrência sem queda.** As decisões usam `claim` condicional (409 para a segunda). Há uma vaga aberta por
  contêiner (índices únicos em pedidos e itens de pacote). O aperto de mão entre aprovação e envio de pacote usa
  `lockShared`. As retiradas simultâneas são resolvidas por `claimState`. `commitApproval` e `commit` gravam revisão,
  contêiner, pedido ou pacote e auditoria numa só transação.
- **Máquina de estados e R-04/R-05/R-18.** Banco e lógica são neutros de idioma (`ContainerState`, números). As
  letras só aparecem na exibição (`StateFormatter`, com *fallback* para as letras em inglês). O congelamento em
  `_STAGING/<pedido>/` confere `mtime`, tamanho e etag da origem depois da cópia, e o envio passa para o job acima
  de 50 MB. Os pedidos presos em `freezing`/`approving` e os pacotes em `accepting` têm recuperação. A
  autoaprovação vem desligada por padrão, e a troca da opção é auditada (só a ressalva F18). Os metadados propostos
  só valem na aprovação.
- **Documentos oficiais.** O transmittal, o relatório final, o registro de metadados e as pastas `Cnn`/`Pnn` usam o
  idioma dos documentos da obra e o informam no cabeçalho (exceto F13).
- **Auditoria encadeada.**
  - O selo é HMAC-SHA256 com chave derivada (e rotulada) do `secret`, sobre JSON canônico (chaves ordenadas em todos
    os níveis).
  - A ponta é travada com `insertIgnoreConflict` e `FOR UPDATE` dentro da transação do chamador. O índice único
    `(chain_id, seq)` entra só depois da selagem do histórico.
  - O verificador acusa lacuna, `prev` trocado, conteúdo alterado, cadeia errada, ponta divergente, obra sem
    registros e registros sem selo, lendo em lotes.
  - A exportação recusa uma cadeia já quebrada e para na ponta conferida. `verifyDocument` confere a cadeia
    interna, o selo do contexto, o campo `time` e o banco (inclusive um banco mais curto). Comparações em tempo
    constante.
  - A trilha guarda o uid, e o nome é resolvido na exibição ("usuário removido").
- **Integridade 5.11.**
  - Amostra determinística por arquivo e dia; tudo o que mudou desde a execução anterior é relido pelo `mtime` do
    armazenamento.
  - O que foi adiado ou deu problema entra no `watch` e é relido, de modo que um problema não "some" por sair da
    amostra.
  - A graça vale por arquivo, com `MAX_DEFERRALS`. Uma cópia fora do lugar dá `misplaced`.
  - Na busca de órfãos, os temporários `.<ID>.review<n>` são ignorados, a ordem das equipes gira e há limite de nós
    com `incomplete`.
  - Aviso só aos administradores (no controller e na barra lateral); a notificação sai só quando a assinatura dos
    problemas muda, e o `dismiss` acontece na recuperação.
  - Os limites (10%, 30 min, 20 000 nós, orçamento de 30 min do job) batem com `docs/integrity.md`, exceto F15.
- **i18n.** `l10n.py check`: ok (nenhuma string sem pt_BR, `.pot` em dia, plurais com `n()`).
- **Privacidade (§0.5).** Nada de norma copiado; os exemplos usam `OBR1`/`example.test`. As migrations usam nomes
  curtos e compatíveis com Oracle e MySQL.

## Resolução (fechamento da fase 5)

Corrigidos antes do fechamento: F1, F2, F4, F5, F9 e R1 (versão 0.5.0, `docs/demo-script.md`, `docs/test-reports/fase-5.md`), com testes novos (`ReviewApiTest`, `PackageApiTest`, `ArchiveApiTest`, `DeliverableApiTest`). Documentação corrigida: F12 (`workflow.md`), F15 (`integrity.md`), F2 (`packages.md`), F4 (`archive.md`), F11 (`container-model.md`). Os demais achados foram adiados para a 0.5.1; a tabela com o tratamento de cada um está em `docs/test-reports/fase-5.md` §5.
