# Revisão N3 — fase 4 (etapas 4.1–4.4)

Escopo: `git diff d00c7aa HEAD -- lib appinfo tests docs` (barramento de eventos, sino, Activity/e-mail, widget do
painel, job diário de prazos). Revisão só de leitura, feita em 2026-12-06 contra o Nextcloud 35.0.3 de `/var/www/nextcloud`.
As sondas abaixo rodaram num teste temporário fora do repositório (`dev/tools/test-server.sh <arquivo>`), que já foi
descartado. `BcfDueDatesTest` e `BcfNotificationsTest` passam (8 testes, 88 asserções). O Psalm foi pulado pelo script
local (PHP 8.3.6 < 8.3.16).

## Veredito

**Não etiquetar v0.4 sem F1, F2 e F3.**

- F1: os guias de instalação foram esvaziados por engano.
- F2: título do apontamento guardado no sino e no Activity, ao contrário do que a documentação afirma, e mostrado sem
  conferir o acesso de novo.
- F3: na primeira execução depois da atualização, e depois de cada importação, sai uma rajada de avisos de "vencido",
  inclusive por e-mail.

Não há IDOR nem XSS. A regra de quem recebe o quê, no momento do envio, está correta e bem testada. As demais
correções podem ficar para a 0.4.1.

## Achados

| ID | Gravidade | Arquivo:linha | Descrição | Cenário / reprodução | Correção sugerida |
|---|---|---|---|---|---|
| F1 | **alta** (impede a etiqueta) | `docs/admin-guide/en/installation.md`, `docs/admin-guide/pt_BR/instalacao.md` (commit `be5fbf1`) | Os dois guias de instalação ficaram **vazios**: blob `e69de29`, 117 linhas apagadas em cada um. O `README.md` (linhas 15 e 38), os `README.md` do guia de administração e a nova seção de prazos ("veja *Instalação*") apontam para eles. | `git show HEAD:docs/admin-guide/en/installation.md \| wc -c` dá `0`. | `git checkout d00c7aa -- docs/admin-guide/en/installation.md docs/admin-guide/pt_BR/instalacao.md` e conferir se havia algo a acrescentar. |
| F2 | **média** | `lib/Notification/DeliveryPlanner.php:84`; `lib/Notification/Notifier.php:252`; `lib/Activity/Provider.php:80`; `docs/notifications.md:51`; `lib/Notification/MessageBuilder.php:21` | O título do apontamento (texto do usuário) vai em `params['title']` e fica gravado em `oc_notifications` e `oc_activity`. `Notifier::prepare` e `Provider::parse` mostram esse título **sem conferir** se quem lê ainda vê os apontamentos da obra. Nada retira os avisos quando a participação termina ou o apontamento é excluído. A documentação diz o contrário: "o banco guarda só … uids, GUIDs, códigos". Gravidade moderada: a pessoa viu o título quando ainda tinha acesso, e nenhum dado novo vaza. Mesmo assim, a afirmação da documentação é falsa, o título fica congelado (não acompanha a renomeação) e o link aponta para algo a que a pessoa já não tem acesso ou que já não existe. | Sonda: `ele1` recebe `topic_assigned` de "Titulo sigiloso" e depois tem a participação encerrada. O sino **e** o Activity de `ele1` continuam com "…atribuiu a você o apontamento TD…-0001 Titulo sigiloso" (no Activity, por até `activity_expire_days`, 365 dias por padrão). O mesmo vale depois de `TopicService::delete`. | (a) Em `Notifier::prepare`, para os assuntos de apontamento, chamar `Recipients::canSeeIssues($notification->getUser(), project_id)` e, sem acesso, lançar `OCP\Notification\AlreadyProcessedException`. Fazer o mesmo se o tópico não existir mais. (b) Em `Provider::parse`, conferir `$event->getAffectedUser()` e, sem acesso, lançar `UnknownActivityException`; o Activity omite o item. (c) Corrigir `docs/notifications.md` §2 e o comentário do `MessageBuilder`: o título é guardado; o idioma é que não é. (d) Documentar que o e-mail já enviado não tem volta (ver F13). |
| F3 | **média** | `lib/Model/DueDatePolicy.php:38`; `lib/Service/DueDateService.php:64`; `docs/notifications.md:18` | `classify` devolve `late` para **qualquer** prazo vencido, sem limite de idade. Na primeira execução do job depois da atualização para 0.4, cada apontamento aberto, atribuído e vencido (de qualquer data) gera sino, Activity e **e-mail**, porque o e-mail de `bimcde_due` vem ligado por padrão. O mesmo acontece depois de uma importação `.bcfzip`: o import preserva `assigned_to` e `due_date` (`BcfImportService.php:377-388`), então a promessa da documentação de que "a importação não dispara eventos" para não encher o sino é contornada pelo job no dia seguinte. | Importar 500 apontamentos antigos, ainda abertos, com responsáveis: no dia seguinte saem 500 avisos de "venceu em …" e os digests por e-mail correspondentes. | Avisar `late` só se o prazo venceu há pouco (por exemplo, `daysLeft >= -7`); passado isso, fica só no widget. Também resolve F4. Documentar o comportamento. |
| F4 | baixa | `lib/Service/DueDateService.php:33,84`; `lib/Db/DueNoticeMapper.php:135`; `docs/notifications.md:122` | A limpeza apaga os registros com `notified_at` de mais de 180 dias. Um apontamento ainda aberto e vencido perde o registro `late` e **é avisado de novo** a cada ~181 dias. A documentação diz "o vencido avisa uma vez". | Sonda: `run()` = 1, `run(+181d)` = 0, `run(+182d)` = 1; o sino fica com dois "venceu em 4 de dezembro de 2026". | Limitar a idade do `late` (F3) ou limpar por `due_date` antigo em vez de `notified_at`. Se a repetição for desejada, documentá-la. |
| F5 | média (hipótese) | `lib/Service/ProjectAccessService.php:45-47`; `lib/Notification/Recipients.php:249`; `lib/Service/DueDateService.php:48` | `ProjectAccessService` guarda os papéis em cache por instância, e os serviços do DI são compartilhados no processo. Com `occ background-job:worker` (`core/Command/Background/JobWorker.php`; o `JobList` usa `Server::get($class)`, linha 321), o processo dura dias e o cache nunca é limpo, porque as mudanças de participação acontecem em outros processos. Assim, quem saiu da obra (ou foi tirado de um grupo-principal) continuaria recebendo avisos de prazo **com título** pelo sino e por e-mail. Não reproduzido: depende do modo worker. | Worker rodando; gestor encerra a participação de `ele1` pela web; no dia seguinte o job ainda acha `ele1` com papel e avisa. | No começo de `DueDateService::run()` chamar `ProjectAccessService::clearCache()`, ou dar a `Recipients` uma consulta sem cache. |
| F6 | média | `lib/Event/EventBus.php:297-301`; `lib/Listener/NotificationListener.php:35-37`; `lib/Listener/ActivityListener.php:346-361`; `docs/notifications.md:15` | O isolamento vale só em relação à ação do usuário. O `EventDispatcher` do NC (`lib/private/EventDispatcher/EventDispatcher.php:72-75`, `ServiceEventListener::__invoke`) não captura exceções por ouvinte. Se o `NotificationListener` (registrado primeiro) falhar, o `ActivityListener` **não roda** naquele evento. Dentro de cada ouvinte, uma falha num destinatário interrompe os seguintes. O e-mail e o sino deixam de concordar, ao contrário da promessa da documentação. | Exceção do `IManager::notify` para o 1.º líder em `TopicCreated`: os demais líderes não recebem nada, nem sino nem Activity. | `try/catch (\Throwable)` com log **por entrega** nos dois ouvintes, ou um ouvinte único que chama sino e Activity em blocos separados. Ajustar a frase da documentação. |
| F7 | baixa | `lib/Service/DueDateService.php:76`; chave `bimcde_dn_key` em `Version000400…:236` | A chave (apontamento, tipo, prazo) não inclui o responsável. (a) Se o prazo é reatribuído, o novo responsável não recebe o D-3 nem o D-0 que o anterior já recebeu. (b) O aviso é **reservado** antes do planejador descartar o destinatário (leitor, ex-membro, conta desabilitada); se o apontamento for reatribuído, ninguém recebe. O relatório 4.4 registra só o caso "reentrar". | Sonda: prazo em 2 dias para `ele1`, job roda, reatribui para `arq1`, job roda de novo: `sent=0` e o sino de `arq1` fica vazio. | Na troca de `assigned_to` (`TopicService::update`), chamar `DueNoticeMapper::deleteByTopic()`, que hoje é **código morto**. Não precisa de migration. Chamar também em `TopicService::delete`. |
| F8 | baixa | `lib/BackgroundJob/DueDatesJob.php:269-270` | `TimedJob` de 24 h com `TIME_INSENSITIVE`: o horário da execução escorrega aos poucos e, com janela de manutenção configurada, pode pular um dia UTC inteiro. Nesse dia o aviso "vence hoje" se perde e vira "venceu" no dia seguinte. | Janela de manutenção 01–05 UTC; a execução derrapa para depois das 05 e só volta na janela seguinte. | Como o job é idempotente, usar intervalo de 4 a 6 h. |
| F9 | informativo | `lib/Model/DueDatePolicy.php:29-31`; `src/views/IssuesTab.vue:397` | O dia é contado no **UTC**, o que está documentado. No Brasil (UTC-3), a partir das 21 h locais o job já está no dia seguinte: "vence hoje" chega na véspera e "venceu" ainda no dia do prazo. A lista da interface marca como vencido desde as 00:00 UTC do próprio dia, enquanto o servidor diz "vence hoje": as duas regras não batem. Prazos importados com hora não UTC caem no dia UTC. | — | Aceitável para v0.4. Alinhar a regra de "vencido" da interface com `DueDatePolicy`; futuramente, usar o fuso do usuário. |
| F10 | baixa | `lib/Dashboard/IssuesWidget.php:38,88`; `lib/Db/TopicMapper.php:84-92` | O widget lê os 200 apontamentos **mais novos** (id DESC) e só depois ordena por urgência. Quem tem mais de 200 abertos atribuídos (ou muitos em obras que já não vê, que também entram na conta) pode não ver os **mais atrasados**, que tendem a ser os mais antigos. | Pessoa com 250 apontamentos abertos; os 50 de id menor, vencidos há meses, não aparecem. | Ordenar no SQL por `due_date IS NULL, due_date ASC`, ou filtrar antes pelas obras visíveis. |
| F11 | baixa | `lib/Service/Bcf/CommentService.php:157-170` | Ao editar, só são avisados os mencionados "novos" em relação ao texto anterior. O autor pode tirar `@x`, salvar, recolocar e salvar de novo, e `x` é avisado de novo a cada ciclo, sem limite (spam de sino e e-mail, já que a menção tem e-mail por padrão). O teto de 20 vale por texto, não por comentário. | Três edições alternando `@ele1`: três avisos de menção. | Guardar quem já foi avisado por comentário (ou consultar o histórico `comment_edited`) e avisar uma vez por pessoa e comentário. |
| F12 | baixa | `lib/Notification/DeliveryPlanner.php:118-131`; `lib/Notification/MessageBuilder.php:51` | `MemberEnded` diz "encerrou a sua participação na obra" mesmo quando a pessoa mantém outra participação ativa (outro papel ou outra equipe). | Membro com `team_member` em ARQ e em ELE; encerra-se a de ARQ. | Mencionar o papel/equipe na frase ou não avisar se ainda há participação ativa. |
| F13 | informativo | `lib/Activity/DueSetting.php:27`, `AssignedSetting.php:27`, `MentionSetting.php:27`; `docs/notifications.md` §3 | O digest por e-mail leva o código da obra e o título do apontamento para fora do Nextcloud, e vem ligado por padrão em três tipos. É aceitável num CDE, mas a documentação não o diz. | — | Uma frase no guia do administrador e na §3: o e-mail contém título e código; o administrador pode mudar os padrões no app Activity. |
| F14 | informativo | `lib/Activity/Setting.php:176-182`; `docs/notifications.md` §3 | `canChangeStream()` = true oferece uma caixa "fluxo" que, como a própria documentação admite, não filtra nada no NC 35. É uma opção da interface que não faz nada. | — | `canChangeStream()` = false (com `isDefaultEnabledStream` = true). |
| F15 | informativo | `lib/Notification/Recipients.php:268` | A expansão de grupo-principal para em 500 pessoas sem registrar nada no log. Um grupo `lead` com 500 pessoas gera 500 notificações e 500 atividades **dentro da requisição** que cria o apontamento. | — | Registrar no log quando o teto é atingido; avaliar entrega por job em fila. |
| F16 | informativo (hipótese) | `lib/Service/Bcf/MentionParser.php:325`; `lib/Notification/Recipients.php:255` | A menção não normaliza maiúsculas. No MySQL (colação sem distinção de caixa), `@Ele1` passa em `isAssignable`, e a notificação fica gravada para o uid `Ele1`, que pode não aparecer para `ele1`. No PostgreSQL, a menção simplesmente falha. | — | Resolver o candidato com `IUserManager::get()` e usar o `getUID()` canônico. |
| F17 | informativo | `lib/Model/DueDatePolicy.php:51-53`; `lib/Db/TopicMapper.php:71` | "Aberto" = qualquer situação fora de `resolved`/`closed`. Uma obra que acrescente uma situação final própria (as listas são editáveis) terá avisos de prazo eternos para ela. | — | Documentar, ou marcar situações finais nas extensões. |

### Testes (lacunas e fragilidades)

| ID | Gravidade | Onde | Observação |
|---|---|---|---|
| T1 | média | `tests/Server/Api/BcfNotificationsTest.php:133` | Não há teste do que acontece com o aviso **já entregue** depois que o acesso é perdido, nem depois da exclusão do apontamento (F2). |
| T2 | baixa | `tests/Server/Api/BcfDueDatesTest.php:149` | O nome do teste fala em "ClosedProjects", mas ele só cobre o ex-membro: obra encerrada não tem teste. Também faltam a reatribuição (F7), a limpeza de 180 dias (F4) e a conta desabilitada no job. |
| T3 | baixa | `tests/Server/Api/BcfDueDatesTest.php:189-191` | O caso do leitor no widget é vazio: `leitor1` não tem apontamento atribuído (e nem pode ter). O teste passaria mesmo sem o filtro. Faltam um ex-membro **com** apontamento atribuído e uma obra encerrada no widget. |
| T4 | baixa | `tests/Unit/Event/EventBusTest.php:44`, `tests/Server/Service/BcfEventsTest.php:158` | Os testes cobrem só "a ação não quebra". Falta o caso "o segundo ouvinte (Activity) ainda roda quando o primeiro falha", que hoje falharia (F6). |
| T5 | baixa | `tests/Server/Api/BcfDueDatesTest.php:64-66` | `day()` usa `time()` do teste e o job usa o `time()` dele: uma execução que atravesse 00:00 UTC muda a classificação. É raro, mas instável; usar um `$now` fixo e passá-lo a `run($now)`. |
| T6 | informativo | `tests/Unit/Service/Bcf/MentionParserTest.php` | Faltam casos de texto grande (desempenho) e de edição com mais de 20 menções. |

### Documentação que não bate com o código

- `docs/notifications.md:51` e o comentário de `MessageBuilder.php:21`: "o banco guarda só … uids, GUIDs, códigos".
  Falso, porque título e motivo são guardados (F2).
- `docs/notifications.md:15`: diz que o ouvinte com defeito fica isolado. Isso vale para a ação do usuário, mas não
  entre o sino e o Activity (F6).
- `docs/notifications.md:122` e os guias de usuário ("uma vez quando o prazo passa"): o aviso repete depois de 180 dias
  (F4). Também não é dito que reatribuir não rearma (F7).
- `docs/admin-guide/*/configuration|configuracao.md`: "veja *Instalação*" aponta para um arquivo vazio (F1).
- `docs/test-reports/4.4.md`: diz "leitor não vê nada" e "obra encerrada não é enviada", mas nenhum dos dois é de fato
  testado (T2, T3).

## Verificado sem problema

- **Destinatários no envio:** o ator nunca é avisado; os uids são deduplicados; contas desabilitadas e inexistentes
  ficam de fora; leitor e ex-membro não recebem eventos de apontamento (`DeliveryPlanner::topic` → `canSeeIssues`). O
  mencionado não recebe também o aviso de comentário (`array_diff` com `mentioned`), e os mencionados passam por
  `isAssignable`, que exclui leitor e ex-membro.
- **Eventos depois do commit:** em `TopicService::create/update`, a publicação vem depois de `commit()`. Os comentários
  usam autocommit. `MemberService` publica depois de gravar e de limpar o cache. Nada é publicado quando a ação é
  recusada ou quando nada mudou. A importação não publica eventos (só o job de prazos reage a ela, F3).
- **Sem IDOR:** o widget usa o `$userId` autenticado da API do painel e filtra obra ativa e papel. O job não recebe
  entrada externa. O link usa `rawurlencode` no GUID.
- **XSS:** o texto rico usa `highlight`/`user`. O digest por e-mail do Activity escapa nomes e links
  (`MailQueueHandler::getHTMLSubject`, `htmlspecialchars`). O comentário em si nunca vai para notificação nem atividade.
- **i18n:** strings literais em `t()`/`n()`. Os plurais (`{issue} is due in %n day`, `Overdue by %n day`,
  `Due in %n day`) têm entrada `_…_::_…_` em `l10n/pt_BR.json`. O idioma vem do destinatário (`IFactory::get(app, $lang)`)
  e a data é formatada no idioma dele.
- **`MentionParser`:** a regex tem quantificadores limitados ({1,64}) e lookbehind fixo; não há risco de ReDoS.
  Ignora e-mails (`a@b.com`). Teto de 20 candidatos.
- **`DueDatePolicy`:** os limites D-3/D-0/vencido estão certos e não dependem da hora; o `horizon` é exclusivo e
  correto. A paginação por id avança também nos itens pulados, e o laço termina. O `claim` com chave única vem antes do
  disparo; o paralelismo foi verificado com o `occ` executado duas vezes. Mudar o prazo rearma.
- **Migration `Version000400…`:** nomes curtos (`bimcde_due_notices`, `bimcde_dn_key`, `bimcde_dn_when`), compatíveis
  com Oracle e MySQL. Chave única de 184 bytes em utf8mb4. Nenhum nome de coluna reservado. O índice cobre `sentKeys`
  (coluna inicial `topic_guid`) e a limpeza (`notified_at`). O crescimento da tabela é limitado pela limpeza de 180 dias.
- **Activity:** os tipos e as `Settings` estão registrados em `info.xml`, e `Filter` restringe ao app. `object_type`
  `bimcde_project` com id numérico está correto para a coluna inteira do Activity. O `Provider` rejeita outros apps e
  assuntos desconhecidos. As consultas por objeto devolvem só as atividades do próprio usuário (`affecteduser`).
- **Assuntos:** ≤ 63 caracteres, e os ids de objeto (GUID com 36 caracteres) cabem nos limites do app Notifications.
- **Privacidade (§0.5):** o diff só traz dados fictícios (`example.test`, `OBR1`, "Gestor Exemplo"); nenhum host
  interno ou credencial.
