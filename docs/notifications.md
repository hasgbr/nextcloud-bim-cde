# Eventos, notificações e avisos

Documento vivo da fase 4. A **seção 1** (eventos de domínio) vale desde a etapa 4.1; as seções de
destinatários, Activity e e-mail são completadas nas etapas 4.2 a 4.4.

## 1. Eventos de domínio (4.1)

Os serviços disparam eventos tipados (`lib/Event/`) **depois** de gravar (e confirmar a transação), pelo
`EventBus`. Quem consome (notificações, Activity, e-mail) os registra como ouvintes comuns do Nextcloud.

Regras:

- Os eventos só carregam dados **neutros de idioma**: uids, GUIDs, códigos, números. O texto é montado por
  quem consome, no idioma do destinatário.
- Um ouvinte com defeito **nunca** desfaz nem quebra a ação do usuário: o `EventBus` registra a falha no log
  (`bimcde: listener of … failed`) e segue.
- Nada é disparado quando a ação é recusada (sem permissão, validação) nem quando nada mudou
  (reenviar os mesmos valores não gera evento).
- A **importação de `.bcfzip` não dispara eventos** de apontamento: milhares de apontamentos de uma vez
  encheriam o sino de todos. A importação tem a sua auditoria (`bcf.imported`) e o evento `imported` no
  histórico de cada apontamento.

| Evento | Quando | Dados (além de obra, código da obra e `actor`) | Disparado por |
|---|---|---|---|
| `TopicCreated` | apontamento criado | GUID, identificador (`OBR1-0042`), título, autor, responsável | `TopicService::create` |
| `TopicAssigned` | responsável definido ou trocado (inclui a atribuição na criação, com `previous` nulo); remover o responsável não dispara | idem + `previous` | `TopicService::create`/`update` |
| `TopicStatusChanged` | situação mudou | idem + `from`, `to` (códigos) | `TopicService::update` |
| `CommentAdded` | comentário novo | idem + GUID do comentário | `CommentService::create` |
| `UserMentioned` | `@uid` num comentário (um evento por pessoa) | idem + GUID do comentário, `mentioned` | `CommentService::create`/`update` |
| `DueDateApproaching` | prazo em 3 dias, hoje ou vencido (`actor` nulo = sistema) | idem + `dueDate`, `daysLeft` | job diário (4.4) |
| `MemberAdded` | participação adicionada | id da participação, tipo (`user`/`group`) e id do principal, papel, equipe | `MemberService::add` |
| `MemberEnded` | participação encerrada | idem + motivo | `MemberService::end` |
| `ContainerSubmitted`, `ContainerApproved`, `ContainerRejected` | decisão A (fase 5, 5.3) | id e código do contêiner, equipe, revisão (+ motivo na rejeição) | `WorkflowService` (5.3) |
| `PackageAuthorized`, `PackageAccepted`, `PackageRejected` | decisão B (fase 5, 5.5) | id e título do pacote (+ motivo na rejeição) | `PackageService` (5.5) |

Os eventos de contêiner e de pacote já existem como classes para que as notificações da fase 4 e o fluxo da
fase 5 usem o mesmo contrato; só passam a ser disparados quando essas etapas chegarem.

### Menções

`@uid` ou `@"uid com espaço"` no texto de um comentário (mesma regra da interface). O servidor só dispara
`UserMentioned` para quem: existe, participa da obra com papel que vê apontamentos (leitor não conta) e não é o
próprio autor. Até 20 pessoas por comentário. Ao **editar** um comentário, só quem passou a ser mencionado é
avisado, e não há `CommentAdded`.
