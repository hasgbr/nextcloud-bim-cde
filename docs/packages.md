# Pacotes de entrega — decisão B (etapa 5.5)

Como contêineres **Compartilhados** viram **Publicados** (ISO 19650-1 §12.5; 19650-2 §5.7; PR 1015 §6). A "decisão B" é tomada sobre o **conjunto** (o pacote): a parte fornecedora líder **autoriza** e a parte requerente **aceita**. Não existe aceitação parcial: o pacote inteiro é publicado ou nada é.

## Resumo do caminho
1. **Rascunho** (`draft`): `team_lead` (só contêineres da própria equipe), `lead` ou `admin` montam o pacote com título, marco (opcional) e contêineres que estão em Compartilhado e fora de outro pacote em andamento. Editável e excluível até ser enviado.
2. **Enviar** (`submit`): para cada item o app confere o arquivo compartilhado contra o registro da aprovação (`sha256`, tamanho) e **congela** a revisão, o hash, o tamanho e o arquivo no item. Um arquivo que não confere bloqueia o envio ("Nada foi enviado") e a divergência vai para a auditoria. O pacote passa a `submitted`; os contêineres ficam **reservados**.
3. **Autorizar / rejeitar** (`lead`): autorizar grava uma linha imutável `authorized` por item e passa a `authorized`; rejeitar exige motivo, libera os contêineres e grava `rejected` por item.
4. **Aceitar / rejeitar** (`appointing`): rejeitar (com motivo) libera tudo, como acima. Aceitar põe o pacote em `accepting` (gravando na mesma instrução quem aceitou e o comentário) e publica em quatro passos: **(1) verificação prévia** de todos os itens, sem alterar nada; **(2) preparação**: cada arquivo congelado é copiado para `_STAGING/pkg<id>/`, fora de `02_PUBLICADO`, e o `sha256` da cópia é conferido; **(3) troca**, item a item e por renomeação: arquiva o publicado anterior (`03_ARQUIVADO/<EQUIPE>/<ID>/<Pnn>/`, conferido contra o hash registrado) e põe o novo no lugar; **(4) um único commit** com as revisões `accepted` (insert-only), os contêineres (estado Publicado, `published_rev + 1`), os itens e o pacote (`accepted`). Se a verificação prévia recusa (arquivo alterado, contêiner que mudou, aceitante que perdeu o papel), **nada foi tocado**: o pacote volta a `authorized` com o motivo em `error` e a parte requerente aceita de novo ou rejeita (409).
5. **Relatório** (GRD/transmittal, PDF): lista os itens com revisão compartilhada, revisão publicada e `sha256`, e as decisões com quem e quando. Sai no **idioma dos documentos da obra** (`settings.document_language`), não no de quem o gera.

## Estados (`bimcde_packages.status`)
| Estado | Significado | Próximos |
|---|---|---|
| `draft` | em montagem | `submitted` (ou exclusão) |
| `submitted` | congelado, aguardando a autorização da parte líder | `authorized`, `rejected` |
| `authorized` | aguardando a aceitação da parte requerente | `accepting`, `rejected` |
| `accepting` | a publicação está em andamento (na hora ou em segundo plano) | `accepted`; fica em `accepting` com `error` se falhar |
| `accepted` / `rejected` | encerrados | — |

`PackageStateMachine` é a tabela declarativa dessas transições (`next()`, `isOpen()`). Decisões gravadas em `container_revisions.decision`: `authorized`, `rejected`, `accepted` (e `archived` para a cópia do publicado substituído).

## Quem pode o quê
| Ação | Quem | Outras condições |
|---|---|---|
| Criar / editar / excluir rascunho, enviar | `admin`, `lead`; `team_lead` só com contêineres das equipes que lidera, e só o rascunho que criou | obra ativa e no modo ISO |
| Autorizar | `lead` | pacote `submitted` |
| Rejeitar na fase de autorização | `lead` | pacote `submitted`; motivo obrigatório |
| Aceitar | `appointing` | pacote `authorized` |
| Rejeitar na fase de aceitação | `appointing` | pacote `authorized`; motivo obrigatório |
| Ver a lista e o relatório | `admin` e `lead`: todos; `appointing`: os que chegaram à sua decisão; equipes: os que têm itens seus e os próprios rascunhos; `reader` e não participantes: nenhum | |

## Garantias
- **Conteúdo aceito = conteúdo autorizado = conteúdo compartilhado.** Cada item carrega `sha256`/tamanho congelados no envio; a publicação copia **o arquivo compartilhado** e confere o hash da origem contra o do item e o do destino contra a origem. Se o arquivo compartilhado foi alterado por fora, nada é publicado e o pacote volta a `authorized` com o erro (a auditoria registra `package.integrity_mismatch` e `package.accept_blocked`).
- **Um contêiner, um pacote aberto.** Índice único em `open_container` (coluna única, aceita vários `NULL` também no Oracle): guarda o id do contêiner enquanto o pacote está aberto e `NULL` depois. Dois pacotes com o mesmo contêiner: um vence, o outro recebe 409.
- **O compartilhado não muda por baixo do pacote.** Enquanto o contêiner está num pacote aberto, `ReviewService` recusa aprovar uma nova revisão e retirar para o WIP (409; com verificações dentro de `performApprove` e na transação de `withdraw`). O envio trava a linha do contêiner (`ContainerMapper::lockShared`) e confere de novo, dentro da transação, que nenhuma aprovação está em curso: aprovação e envio não passam um pelo outro.
- **Decisões concorrentes.** `PackageMapper::claim`/`claimDecision` são UPDATEs condicionais (compare-and-set): só uma decisão tira o pacote do estado anterior; a outra recebe 409. Durante `accepting` nenhuma decisão concorrente é aceita.
- **Uma execução por vez, e quem perde a reserva para.** `process()` reserva o pacote com `PackageMapper::lease`, que devolve um token (troca otimista sobre `touched_at`); o token é renovado a cada item. Uma execução que perde a reserva para sem gravar (`LeaseLostException`), e o commit final só vale uma vez (compare-and-set sobre o pacote e sobre cada item).
- **Idempotência e retomada.** Os passos 2 e 3 reconhecem pelo `sha256` o que já foi feito (cópia preparada, arquivo já no lugar) e o commit só grava uma vez; como o banco só muda no passo 4, um processo que morre antes dele não deixa pacote meio publicado nos registros. `ReviewRecoveryJob` (10 min) chama `PackageService::recoverStuck()` para pacotes em `accepting` parados há mais de `review_stuck_minutes`.
- **Publicado anterior nunca se perde.** É copiado para `03_ARQUIVADO/<EQUIPE>/<ID>/<Pnn>/` e conferido contra o hash registrado na sua aceitação antes de ser substituído; se não bate, a publicação é abortada e nada é apagado.
- **Retomada depois de a troca começar.** A verificação prévia só devolve o pacote a `authorized` enquanto nada foi colocado em `02_PUBLICADO`. Se uma execução anterior já colocou ou arquivou algum item, a retomada não reavalia o papel de quem aceitou e uma falha deixa o pacote em `accepting` com o erro (nunca volta a `authorized` com conteúdo não aceito já publicado — revisão N3, F2).
- **Rejeição não apaga nada.** As revisões compartilhadas continuam como estão; o trabalho segue no WIP; cada item recebe uma linha `rejected` no histórico.
- **Insert-only.** `container_revisions` nunca é alterada; `package_items` só ganha `published_*` ao publicar.
- **Erros.** O pacote guarda só mensagens do próprio fluxo; qualquer outro erro aparece como "Unexpected error; see the server log".
- **Separação de funções.** Quem criou ou enviou o pacote pode autorizá-lo, e quem autorizou pode aceitá-lo (se tiver os dois papéis); nesses casos a auditoria registra `package.self_authorized` e `package.self_accepted`.

## Execução assíncrona
Pacotes com mais de 5 itens (`PackageService::ASYNC_ITEMS`) ou cujos arquivos somam mais de `review_async_bytes` (padrão 50 MiB) são publicados por `PackageJob` (`QueuedJob`): a resposta de `accept` volta com `status: "accepting"` e a interface acompanha até terminar. O job usa a conta de serviço e o aceitante gravado no pacote, e reconfere que a obra continua ativa e que o aceitante continua `appointing`. Exige o cron do sistema.

## Histórico e tags
A linha do tempo do contêiner (aba CDE) mostra `authorized`, `rejected` e `accepted` com o código no idioma de quem lê (`C02`, `P01`) e abre a cópia vigente ou a arquivada da revisão publicada. O arquivo publicado recebe a tag de sistema "CDE: Published"; a cópia arquivada, "CDE: Archived".

## PDF do relatório
Gerado por `lib/Pdf/SimplePdf.php` (ADR-005): fontes padrão do PDF (Courier), codificação WinAnsi (português e inglês); caracteres fora dela viram `?`. Saída determinística, sem dependências. Texto em NFC; a tabela cabe na margem (verificado a cada linha); o título do documento vai em UTF-16BE; se algum caractere foi trocado por `?`, o relatório traz um aviso.

## Limitações conhecidas (etapas seguintes)
- Rejeição de pacote ainda não cria apontamentos BCF vinculados (ISO-12).
- Sem comando `occ` para abortar um pacote preso em `accepting` (só retoma).
- Lista de pacotes sem paginação (limite de 200, mas sem consultas N+1: itens, contêineres e equipes são lidos de uma vez).
- O texto de erro guardado no pacote fica no idioma de quem disparou a execução.
- Arquivamento explícito e encerramento da obra: etapa 5.6.
