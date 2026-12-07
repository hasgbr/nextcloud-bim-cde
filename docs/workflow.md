# Fluxo de revisão — decisão A (etapa 5.3)

Como um arquivo do trabalho em andamento (WIP) vira **Compartilhado** (ISO 19650-2 §5.6; PR 1015 §6). O fluxo é a "decisão A": verificação, revisão e aprovação pela própria equipe de tarefa antes de compartilhar. A "decisão B" (pacotes, autorização e aceitação, que leva a Publicado) é a etapa 5.5 e está em [`packages.md`](packages.md). Enquanto um contêiner está num pacote aberto, aprovar uma nova revisão e retirá-lo para o WIP são recusados (409).

## Resumo do caminho
1. **Enviar para revisão** (`submit`): quem é membro da equipe dona do WIP escolhe o arquivo e a adequação. O app confere o nome (convenção da 5.2), **congela** o conteúdo em `CDE/<OBRA>/_STAGING/<revisão pendente>/<ID>.<ext>` e grava `sha256` e tamanho. A pasta de preparação não é compartilhada com ninguém: quem revisa lê o conteúdo **pelo app** (`…/content`).
2. **Decidir** (`approve` / `reject`): o líder da **mesma** equipe (`team_lead`) decide. Quem enviou não aprova o próprio envio, salvo a configuração da obra `workflow.allow_self_approval` (auditada como `review.self_approved`).
3. **Aprovado**: a revisão compartilhada anterior (se houver) vai para `Obra/03_ARQUIVADO/<EQUIPE>/<ID>/<Cnn>/`, o arquivo congelado vai para `Obra/01_COMPARTILHADO/<EQUIPE>/`, o `sha256` do destino é conferido e, numa só transação, grava-se a revisão (insert-only), o contêiner e o pedido.
4. **Rejeitado**: o motivo é obrigatório (e, opcionalmente, até 20 alterações pedidas); o staging é apagado e o trabalho segue no WIP. Nada compartilhado muda.
5. **Retirar** (`withdraw`): o líder volta um contêiner Compartilhado para o WIP. A revisão compartilhada **continua visível** (é histórico); o código passa a mostrar a próxima revisão em andamento (ex.: `C02.01`).

## Estados do pedido de revisão (`bimcde_reviews.status`)
| Estado | Significado | Próximos |
|---|---|---|
| `freezing` | o app está copiando o arquivo para o staging (só em arquivos grandes, assíncrono) | `pending`, `failed` |
| `pending` | congelado, aguardando decisão | `approving`, `rejected`, `cancelled` |
| `approving` | a aprovação está sendo executada | `approved`, `pending` (com `error`) |
| `approved` / `rejected` / `cancelled` | encerrados | — |
| `failed` | não foi possível congelar; o espaço é liberado | — |

`ContainerStateMachine` é a tabela declarativa dessas transições. Decisões gravadas em `container_revisions.decision`: `submitted`, `approved`, `rejected`, `cancelled`, `withdrawn`.

## Quem pode o quê
| Ação | Quem | Outras condições |
|---|---|---|
| Enviar | membro ou líder da **equipe dona** do WIP onde está o arquivo | o arquivo está no WIP da equipe; nome válido; adequação válida para o estado Compartilhado; contêiner não arquivado; obra ativa e no modo ISO |
| Aprovar / rejeitar | `team_lead` da equipe dona | só em `pending`; autor ≠ aprovador, salvo `allow_self_approval` |
| Cancelar | quem enviou (se ainda é da equipe) ou o líder da equipe | só em `pending` |
| Retirar para o WIP | `team_lead` da equipe dona | contêiner Compartilhado sem pedido aberto |
| Ver o conteúdo em revisão | só a equipe dona; nunca por share | pedido com conteúdo em staging |
| Ver a fila | a equipe dona vê os seus pedidos; o `admin` vê os metadados de todos (não o conteúdo) | `lead`, `appointing`, `reader` não veem o WIP de outras equipes |
| Lista de contêineres | `admin`, `lead` e `appointing` veem todos; os demais veem os da própria equipe e os já compartilhados | |
| Ligar/desligar a autoaprovação | `admin` | auditado (`workflow.settings_changed`) |

## Checklist de revisão e verificações automáticas (etapa 5.7)
Atende o ISO-13 (critérios do 19650-4 §7). Configuração em `settings.review_checklist`, editada só pelo `admin` (aba "Revisões").

- **Automáticas**, feitas ao congelar e guardadas em `checklist_result.automatic` (chaves neutras de idioma): `name`, `metadata`, `integrity` (`sha256` e tamanho) e, só para `.ifc`, `ifc_schema`. A verificação do esquema lê o cabeçalho STEP do **arquivo congelado** (`lib/Ifc/StepHeader.php`: primeiros 64 KiB, `FILE_SCHEMA`, `FILE_DESCRIPTION`, sistema de origem de `FILE_NAME`; o autor e a organização do cabeçalho **não** são guardados). Famílias: `IFC2X3`, `IFC4`, `IFC4X3` (`IFC4X3_ADD2` etc. contam como `IFC4X3`). A obra pode restringir os esquemas aceitos; só então a verificação **bloqueia** a aprovação (cabeçalho ilegível também bloqueia). Sem restrição, só registra. A regra é **reavaliada com a configuração de agora** na hora de aprovar.
- **Manuais**: seis critérios padrão, um por categoria (CDE, conformidade, continuidade, comunicação, consistência, completude) e até 20 critérios próprios da obra. Cada um pode ser desligado ou obrigatório; por padrão nenhum é obrigatório (a 5.3 continua igual). Ao aprovar, o líder envia `checked`; faltando um obrigatório, o servidor recusa (400) **antes** de reservar o pedido, que continua `pending`. O resultado vai em `checklist_result.manual` e, com a parte automática, para a linha imutável `approved` do histórico.
- Rejeitar nunca é bloqueado pelo checklist.
- **Não feito** (adiado): comparação com a revisão anterior (contagem de elementos por tipo, no cliente) e validação IDS com um `.ids` em `04_REFERENCIA`.

## Garantias
- **Conteúdo aprovado = conteúdo enviado.** Editar o WIP depois do envio não muda o que está em revisão: o congelamento confere mtime, tamanho e etag antes e depois da cópia, e a aprovação compara o `sha256` do staging e o do destino (R-04). Não há trava de arquivo (`ILockingProvider`): uma gravação no mesmo instante é detectada pelo etag e recusada; o autor envia de novo.
- **Uma revisão aberta por contêiner.** Índice único (`container_id`, `open_slot`): `open_slot` é 1 enquanto o pedido está aberto e `NULL` depois. Dois envios simultâneos: um vence, o outro recebe 409.
- **Decisões concorrentes.** `ReviewMapper::claim(id, from[], to)` é um UPDATE condicional (compare-and-set): só uma decisão tira o pedido de `pending`; a outra recebe 409. Gravar a aprovação, rejeitar e cancelar também são condicionais e transacionais; retirar para o WIP troca o estado do contêiner com `claimState`.
- **Uma execução por vez.** `process()` reserva o pedido com `ReviewMapper::lease` (troca otimista sobre `touched_at`, em microssegundos): duas execuções simultâneas (serviço, job, recuperação) leem o mesmo valor e só uma segue.
- **Metadados só na aprovação.** Adequação, título, descrição e classificação propostos ficam no pedido (`proposed`) e só passam para o contêiner quando a aprovação é gravada. Um pedido rejeitado, cancelado ou com falha não altera o que as outras equipes veem do que já está compartilhado.
- **Cópia, nunca movimento, e verificada.** `FileCopier` copia em stream, relê o destino e confere o hash; se a cópia falha, apaga o parcial.
- **Troca segura do arquivo compartilhado.** A aprovação (1) confere o staging, (2) arquiva e confere a revisão anterior, (3) copia o conteúdo novo para um nome provisório `.<ID>.<ext>.review<pedido>` na pasta de destino e o confere (nada mudou até aqui; uma falha devolve o pedido a `pending`), (4) só então apaga o arquivo antigo — **apenas se é exatamente a revisão registrada e já arquivada**; um arquivo estranho com o mesmo nome aborta a aprovação sem apagar nada — e dá o nome definitivo, (5) grava a decisão numa transação. Uma falha depois do passo 4 **não** devolve o pedido a `pending` (o líder poderia rejeitar e deixar a pasta sem a revisão vigente): ele fica em `approving` com o erro e é retomado.
- **Recuperação de pedidos presos.** O Nextcloud tira um job em fila da fila antes de rodá-lo; se o processo morre, nada o reexecutaria. `ReviewRecoveryJob` (a cada 10 min) chama `recoverStuck()`, que reexecuta `process()` dos pedidos em `freezing`/`approving` sem avançar há mais de `review_stuck_minutes` (padrão 30, mínimo 5). A reexecução é idempotente: staging parcial é recriado; se o staging sumiu mas o destino já tem o `sha256` esperado, só o registro é gravado.
- **Reconferência no job.** Ao executar uma aprovação (talvez muito depois da decisão), o serviço confere que a obra continua ativa e que quem aprovou continua líder da equipe.
- **Arquivamento da revisão anterior** antes da nova: se o arquivo compartilhado anterior não bate com o `sha256` registrado, o fato é auditado (`review.integrity_mismatch`), a aprovação não prossegue e nada é apagado.
- **Um contêiner mantém o tipo de arquivo** entre as revisões (`X.ifc` e `X.rvt` são o mesmo ID): um envio com outra extensão é recusado.
- **Insert-only.** `container_revisions` nunca é alterada; a ordem das revisões e as letras exibidas vêm do enum + números (`docs/container-model.md`).
- **Erros.** O pedido guarda só mensagens do próprio fluxo; qualquer outro erro aparece como "Unexpected error; see the server log" e o detalhe fica no log do servidor.

## Execução assíncrona
Arquivos acima de `review_async_bytes` (padrão 50 MiB, `IAppConfig`) são processados por `ReviewJob` (`QueuedJob`): o pedido nasce `freezing` e a interface mostra "Congelando o arquivo…" (consulta periódica). O mesmo vale para aprovar ("Compartilhando…"). O job usa a conta de serviço e o usuário do pedido guardado no banco, **não** o usuário que "ficou logado". Exige o cron do sistema (ou `occ background-job:worker`). Se o processo morre no meio, `ReviewRecoveryJob` retoma o pedido.

## Histórico e tags de sistema (etapa 5.4)
- `GET …/containers/{id}` e `GET …/files/{fileId}/container` devolvem os metadados e a linha do tempo de `bimcde_container_revisions` (somente inserção). Cada linha mostra a decisão, o código **no idioma de quem lê**, o autor (`null` se a conta foi removida), a data, o comentário, as alterações pedidas, o `sha256` e o tamanho. O `fileId` só vem se o usuário pode abrir a cópia (revisão compartilhada atual ou cópia arquivada em `03_ARQUIVADO`). A visibilidade é a de `ReviewService::canSeeContainer`: a mesma regra da lista de contêineres.
- `ContainerTagger` espelha o estado em tags de sistema "CDE: Work in progress/Shared/Published/Archived" (`userVisible`, não atribuíveis por usuários; criadas no idioma padrão da instância; ids em `IAppConfig`, chaves `tag_<estado>`), para busca e filtro nativos do Files. A tag é aplicada nas transições: arquivo do WIP ao enviar, arquivo compartilhado ao aprovar, cópia arquivada ao arquivar. Falhas ao etiquetar só vão para o log: a tag é conveniência, o banco é a fonte.

## Idiomas
Letras e nomes de estado seguem o idioma de quem lê. O **caminho de arquivamento** usa as letras no idioma do documento da obra (`settings.document_language` ou, sem ele, o idioma do template), para que a pasta não mude de nome com o usuário (`03_ARQUIVADO/ARQ/<ID>/C01/` numa obra pt_BR, `S01` numa obra en).

## Limitações conhecidas (para etapas seguintes)
- Comparação visual lado a lado com a revisão anterior: 5.7 (junto com o checklist).
- Ligação entre a rejeição e apontamentos BCF (ISO-12): ainda não; as alterações pedidas ficam no próprio registro.
- Aviso de nome fora da convenção ao salvar no WIP (`NodeWrittenEvent`): opcional, não feito; o envio bloqueia.
- `wip_version` não é incrementada a cada salvamento do WIP.
- Se `approving` não avança depois de várias retomadas (por exemplo, o staging foi apagado à mão), é preciso intervenção do administrador: ver o erro no pedido e na auditoria (`review.failed`). Não há ainda um comando `occ` para abortar um pedido preso.
- O caminho de arquivamento é **recalculado** a cada leitura com o idioma dos documentos da obra (não é gravado). Hoje `document_language` não tem tela nem comando e vale o idioma do template; não o mude depois de haver revisões arquivadas, ou os links das antigas deixam de abrir (revisão N3, F12; gravar o caminho fica para a 0.5.1).
- Retomada depois da troca: se uma execução cai depois de o arquivo compartilhado ser trocado, a retomada termina a aprovação mesmo que o líder que decidiu tenha saído da obra; o pedido nunca volta a `pending` depois da troca (revisão N3, F1).
- A lista de pedidos é limitada a 200 e a de contêineres não tem paginação.
- Comparação com a revisão anterior e validação IDS: adiadas (ver o checklist, 5.7).
- Coluna de estado e revisão na lista do Files: não feita (exigiria consulta em lote); o estado aparece na aba CDE e nas tags de sistema. A tag "Publicado" é aplicada na aceitação do pacote (5.5); a de "Arquivado" também nas cópias arquivadas, e o arquivamento explícito (administrador, com o encerramento da obra) está em `docs/archive.md` (5.6).
- Os nomes das tags de sistema são criados no idioma padrão da instância e não mudam com o idioma de quem vê.
