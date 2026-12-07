# Eventos, notificações e avisos

Documento vivo da fase 4. A **seção 1** (eventos de domínio) vale desde a etapa 4.1; a **seção 2** (sino) desde a 4.2;
Activity e e-mail são completados nas etapas 4.3 e 4.4.

## 1. Eventos de domínio (4.1)

Os serviços disparam eventos tipados (`lib/Event/`) **depois** de gravar (e confirmar a transação), pelo
`EventBus`. Quem consome (notificações, Activity, e-mail) os registra como ouvintes comuns do Nextcloud.

Regras:

- Os eventos só carregam dados **neutros de idioma**: uids, GUIDs, códigos, números. O texto é montado por
  quem consome, no idioma do destinatário.
- Um ouvinte com defeito **nunca** desfaz nem quebra a ação do usuário: o `EventBus` registra a falha no log
  (`bimcde: listener of … failed`) e segue. O dispatcher do Nextcloud **não** isola um ouvinte do outro: por isso o sino e
  o Activity capturam, cada um, a falha de **cada destinatário** e seguem para o próximo.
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
| `ContainerSubmitted`, `ContainerApproved`, `ContainerRejected` | decisão A (fase 5, 5.3) | id e código do contêiner, equipe, revisão (+ motivo na rejeição) | `ReviewService` (5.3) |
| `PackageAuthorized`, `PackageAccepted`, `PackageRejected` | decisão B (fase 5, 5.5) | id e título do pacote (+ motivo na rejeição) | `PackageService` (5.5) |

Os eventos de contêiner e de pacote são disparados pelo fluxo da fase 5 (`ReviewService`, `PackageService`) e consumidos
pelo `DeliveryPlanner` com o mesmo contrato dos eventos de apontamento.

### Menções

`@uid` ou `@"uid com espaço"` no texto de um comentário (mesma regra da interface). O servidor só dispara
`UserMentioned` para quem: existe, participa da obra com papel que vê apontamentos (leitor não conta) e não é o
próprio autor. Até 20 pessoas por comentário. Ao **editar** um comentário, só quem passou a ser mencionado é
avisado, e não há `CommentAdded`.

## 2. Notificações do sino (4.2)

`DeliveryPlanner` decide **quem** recebe o quê (lista de `Delivery`: uid, assunto, parâmetros, objeto); o
`NotificationListener` entrega essa lista ao sino com `NotificationSender` e o `ActivityListener` (§3) ao Activity,
de modo que as duas vias nunca discordam. `Notifier::prepare` monta o texto
**no idioma de quem recebe**, a cada leitura (o banco guarda o assunto e os parâmetros: uids, GUIDs, códigos e o **título do apontamento** ou o motivo, que são
texto do usuário). Ao mostrar um aviso de apontamento, `Notifier::prepare` (e `Activity\Provider::parse`) confere de
novo se quem lê ainda participa da obra com papel que vê apontamentos; se não, o aviso some (`AlreadyProcessedException`
/ `UnknownActivityException`) em vez de mostrar o título. Rótulos de situação e de papel e o nome da pessoa também são resolvidos ali.

Regras comuns: nunca se notifica o próprio ator; eventos de apontamento só chegam a quem ainda **participa da obra com
papel que vê apontamentos** (leitor e quem saiu não recebem títulos); contas desabilitadas são ignoradas; cada pessoa
recebe no máximo uma notificação por evento.

| Evento | Destinatários | Assunto (`subject`) |
|---|---|---|
| `TopicCreated` | membros `lead` da obra, menos o responsável (que recebe a atribuição) | `topic_created` |
| `TopicAssigned` | o novo responsável | `topic_assigned` |
| `TopicStatusChanged` | autor e responsável | `topic_status_changed` |
| `CommentAdded` | autor e responsável do apontamento | `comment_added` |
| `UserMentioned` | a pessoa mencionada; **substitui** o aviso de comentário que ela receberia | `user_mentioned` |
| `MemberAdded` | a própria pessoa (só participação de usuário; grupo não gera aviso) | `member_added` |
| `MemberEnded` | a própria pessoa, com o motivo na mensagem | `member_ended` |
| `ContainerSubmitted` (5.3) | líderes da equipe dona do contêiner | `container_submitted` |
| `ContainerApproved` / `ContainerRejected` (5.3) | quem enviou o contêiner (rejeição leva o motivo) | `container_approved` / `container_rejected` |
| `PackageAuthorized` (5.5) | membros `appointing` (a aceitação é deles) | `package_authorized` |
| `PackageAccepted` / `PackageRejected` (5.5) | membros `lead` (rejeição leva o motivo) | `package_accepted` / `package_rejected` |
| `DueDateApproaching` (4.4) | o responsável (sem ator: é o job diário) | `topic_due_soon` (1 a 3 dias), `topic_due_today`, `topic_overdue` |

Cada notificação tem link para o apontamento (`/apps/bimcde/#/projects/<id>/issues/<guid>`) ou para a obra. Os
eventos da fase 5 já têm texto e regra de destinatário; só passam a aparecer quando 5.3 e 5.5 os dispararem.

Testes: `NotificationListenerTest` (matriz, sem Nextcloud) e `BcfNotificationsTest` (sino real, lido pela API do app
Notifications como cada destinatário, em pt_BR e en).

### Avisos de sistema (fora dos eventos de domínio)

Alguns avisos não vêm de um evento de domínio: são enviados direto por `NotificationSender` e `Notifier::prepare` os monta **antes** da conferência de apontamentos, porque não têm título de apontamento.

| Assunto | Quando | Quem recebe | Texto (en) |
|---|---|---|---|
| `account_deletion_blocked` | exclusão de conta protegida recusada (1.10) | administradores do Nextcloud | "Deletion of the protected account … was blocked" |
| `trash_restored`, `trash_restore_failed` | restauração da lixeira da obra concluída ou falha (1.10) | quem pediu | "… was restored in project …" |
| `integrity_warning` | a verificação de integridade (5.11) achou divergência nova nos arquivos da obra | administradores da obra **que ainda o são** na hora de ler (senão o aviso some) | "Integrity check of project …: N problems found" |

## 3. Activity e e-mail (4.3)

Os mesmos eventos e destinatários da §2 (um `Delivery` por pessoa e evento) também entram no **fluxo de atividades**
do app Activity, que serve de base ao e-mail. O texto é montado por `MessageBuilder`, o mesmo do sino, no idioma de
quem lê (`Activity\Provider::parse`).

| Tipo (identificador do Activity) | Eventos | Aparece em "Configurações pessoais › Notificações" como | E-mail por padrão |
|---|---|---|---|
| `bimcde_assigned` | `TopicAssigned` | "An issue is **assigned** to me" | **sim** |
| `bimcde_mention` | `UserMentioned` | "I am **mentioned** in a comment" | **sim** |
| `bimcde_status` | `TopicStatusChanged` | "The **status** of one of my issues changes" | não |
| `bimcde_comment` | `CommentAdded` | "Someone **comments** on one of my issues" | não |
| `bimcde_created` | `TopicCreated` | "A new issue is created (lead appointed party)" | não |
| `bimcde_due` | `DueDateApproaching` | "The **due date** of one of my issues is near or has passed" | **sim** |
| `bimcde_member` | `MemberAdded`, `MemberEnded` | "My **participation** in a project changes" | não |

- O fluxo (`Filter` "CDE BIM") lista só os tipos do app; o objeto da atividade é a **obra** (`bimcde_project` + id,
  porque `object_id` do Activity é inteiro) e o link leva ao apontamento.
- E-mail: cada pessoa escolhe por tipo (guardado em `activity` / `notify_email_<tipo>`) e o Activity junta os itens num
  digest enviado pelo job do próprio Activity (`occ activity:send-mails` força o envio). O digest sai no idioma do
  destinatário. A opção "notificação" do Activity fica desligada: o sino já cobre.
- O app Activity do Nextcloud 35 grava o evento sempre e não filtra o fluxo pela escolha do usuário; por isso as opções
  do app **não oferecem** a caixa "fluxo" (só a de e-mail).
- O e-mail leva o **código da obra e o título do apontamento** para fora do Nextcloud (como todo e-mail de atividade).
  Os padrões (e-mail ligado para atribuição, menção e prazo) podem ser mudados pelo administrador em Administração ›
  Atividade; cada usuário escolhe os seus.
- Os eventos de contêiner e pacote (fase 5) entram no Activity quando 5.3 e 5.5 existirem.

Testes: `BcfActivityTest` (fluxo lido pela API do Activity em pt_BR e en, fila de e-mail conforme a escolha do usuário
e digest enviado a um receptor SMTP de teste e lido de verdade).

## 4. Prazos e painel (4.4)

**Job** `DueDatesJob` (a cada 6 horas) → `DueDateService::run()`: para cada apontamento **aberto** (situação diferente de
`resolved` e `closed`) com responsável e prazo, em obra ativa, dispara `DueDateApproaching` com os dias que faltam,
contados por **dia no UTC** (o mesmo em que `due_date` é gravado):

| Faltam | Aviso (`DueDatePolicy`) | Assunto | Texto (pt_BR) |
|---|---|---|---|
| 1 a 3 dias | `soon` (D-3) | `topic_due_soon` | "… vence em N dias" |
| 0 | `today` (D-0) | `topic_due_today` | "… vence hoje" |
| de −1 a −7 | `late` | `topic_overdue` | "… venceu em <data>" |
| menos de −7 | — | — | atraso antigo: continua no painel, não gera aviso |

- **Idempotência:** cada aviso é gravado em `bimcde_due_notices` com a chave única (apontamento, tipo, prazo) **antes**
  de ser disparado; rodar o job duas vezes no mesmo dia, ou duas execuções em paralelo, avisa uma vez só. O tipo
  `soon` vale para qualquer dia de 1 a 3 (não se perde se o cron atrasar), mas só é enviado uma vez por prazo; o
  vencido avisa uma vez, até 7 dias depois do prazo (atrasos mais antigos, por exemplo trazidos por uma importação ou
  anteriores à atualização, não geram rajada de avisos). **Mudar o prazo ou reatribuir o apontamento rearma** os
  avisos. Situações finais próprias de uma obra (além de `resolved`/`closed`) contam como abertas.
- Destinatário: só o responsável, e só se ainda participa da obra com papel que vê apontamentos. Sem responsável não
  há aviso. Entra no sino, no Activity (tipo `bimcde_due`, e-mail ligado por padrão) como os demais.
- O job roda a cada 6 horas (o aviso de cada prazo sai uma vez só; o intervalo curto evita perder um dia por atraso do
  cron). Os registros com mais de 180 dias são apagados pelo próprio job.

**Widget do painel** `bimcde_issues` ("Meus apontamentos e pendências", `IAPIWidgetV2`): os apontamentos abertos
atribuídos a quem abre o painel, em obras ativas em que ainda tem papel que vê apontamentos, **os mais atrasados
primeiro**, depois por prazo e por fim os sem prazo; subtítulo "OBRA · Situação · Vence em N dias". As **revisões
aguardando minha decisão** entram na fase 5 (decisão A) com o mesmo widget.

Testes: `DueDatePolicyTest` (regra de dias), `NotificationListenerTest` (destinatário e assuntos) e `BcfDueDatesTest`
(job real, bell/Activity em pt_BR e en, idempotência, rearme, `occ background-job:execute` duas vezes, widget pela API
do painel).
