# Revisão de segurança — etapa 1.10 (trava de exclusão e lixeira da obra)

Revisão somente leitura do diff `main...etapa/1.10-trava-exclusao`, confrontada com o código do
Nextcloud 35.0.3 instalado na instância de desenvolvimento. Nada foi executado contra a instância.

Resumo por severidade:

| Severidade | Qtde | Achados |
|---|---|---|
| Crítico | 0 | — |
| Alto | 0 | — |
| Médio | 2 | M1 (destrava forjável pela API de config de apps), M2 (listagem lê a lixeira inteira da `cde` a cada requisição) |
| Baixo | 4 | B1 (movimentação do `verify` pode sobrescrever), B2 (job não revalida o status da obra), B3 (escopo por caminho textual, não pela identidade da pasta), B4 (oráculo de modo da obra antes da checagem de papel) |
| Informativo | 7 | I1–I7 |

---

## 1. Trava de exclusão de conta protegida

### M1 — Médio: a destrava "só pelo terminal" pode ser forjada pela API web de configuração de apps

- Arquivos: `lib/Service/ProtectionUnlockService.php:34-35` (chaves `unlock_grant`/`unlock_pending` em `IAppConfig`), `:88-96` (`consume` só lê o JSON), `lib/Service/ProtectedAccounts.php:50-53` (`service_account` e `protected_accounts` também em `IAppConfig`).
- Causa: o `provisioning_api` do core expõe `POST /ocs/v2.php/apps/provisioning_api/api/v1/config/apps/{app}/{key}` (`AppConfigController::setValue`) a qualquer administrador web, com confirmação de senha. A única lista de bloqueio é `installed_version`, `enabled`, `types` e algumas chaves do core; chaves do `bimcde` são graváveis. Quando a chave não tem tipo conhecido, ela é gravada como *mixed*, e o `getValueString(..., lazy: true)` do app a lê normalmente (o `AppConfig` devolve valores não-lazy mesmo com `lazy: true`).
- Exploração: um administrador web (ou uma sessão de admin sequestrada, que passe pela confirmação de senha) grava `bimcde/unlock_grant = {"uid":"cde","until":4102444800}` e em seguida exclui a conta `cde` pela tela de usuários. O listener chama `consume()`, que aceita a liberação: a exclusão passa e fica registrada como `account.deletion_allowed`. Variantes: trocar `bimcde/service_account` para outro uid e esvaziar `bimcde/protected_accounts`, o que também derruba a trava de login.
- Contexto: um admin web também pode **desativar o app** pela interface e depois excluir a conta, o que o docblock do listener já reconhece ("nem o app desativado"). Por isso não classifiquei como alto. Ainda assim, o desenho da 1.10 promete que a destrava "só existe pelo terminal do servidor", e isso não é verdade hoje.
- Correção sugerida:
  1. Assinar a liberação com um segredo que o admin web não lê nem grava, por exemplo `hash_hmac('sha256', "$uid|$until", $config->getSystemValueString('secret'))`, guardar o MAC junto e conferi-lo com `hash_equals` em `consume()`. O `config.php` só é alterável pelo terminal.
  2. Ou guardar a liberação fora do `appconfig` (tabela própria do app, sem endpoint).
  3. Fazer o setup check comparar `service_account`/`protected_accounts` com uma cópia assinada da mesma forma e acusar alteração.
  4. Documentar no runbook que desativar o app pela web derruba a trava. Uma checagem posterior (setup check, ou auditoria do `admin_audit`) torna isso visível.

### Itens verificados e corretos

- Prioridade 1000 em `BeforeUserDeletedEvent` (`lib/AppInfo/Application.php`): roda antes dos listeners do core (`UserDeletedFilesCleanupListener`, `files_trashbin`, `dav`, sharing, todos com prioridade 0). O `EventDispatcher` não captura exceções, e `User::delete()` (`lib/private/User/User.php:263-271`) só grava a marca `deleted` e chama o backend **depois** do evento. Assim a exceção aborta a exclusão sem efeito colateral. O `CleanupDeletedUsers` também passa por `User::delete()`.
- Exceções engolidas: só auditoria e notificação ficam em `safely()`. A checagem e o `throw` ficam fora dele, e a falha é segura.
- Código: 12 caracteres em `[A-Z0-9]` (cerca de 62 bits) vindos de `ISecureRandom`, guardado só como SHA-256 e comparado com `hash_equals`. Validade de 10 minutos, uso único (o pendente é apagado no `confirm`), um único pendente por vez.
- Liberação de uma conta não serve para outra: `consume()` compara o uid e apaga a liberação em **qualquer** tentativa de exclusão protegida, inclusive de outra conta. É falha segura: a tentativa errada gasta a liberação.
- O código só vai para a saída do `occ`. Não aparece em log, auditoria (só o motivo, truncado em 500 caracteres) nem notificação.
- Os comandos só existem no `occ`, ou seja, para quem já tem shell como o usuário do servidor web.
- A mensagem do `OCSForbiddenException` só chega a quem pode excluir contas (admin ou subadmin) e revela apenas que a conta é protegida.
- A notificação vai ao grupo `admin`, em texto puro (`setParsedSubject`/`setParsedMessage`), com o ator real (`occ` no terminal, uid na web).

### Informativos da trava

- **I1** — `ProtectionUnlockService.php:88-96`: `consume()` lê e apaga sem atomicidade. Duas exclusões simultâneas da **mesma** conta poderiam ambas passar. Isso não tem efeito prático, porque a segunda falha no backend. Não precisa de correção.
- **I2** — O código de `confirm` é passado como argumento de linha de comando e fica visível em `ps` e no histórico do shell. O risco é baixo (uso único, 10 minutos, e quem lê o histórico já tem o terminal). Se quiser, aceite o código por `stdin` ou por pergunta interativa.
- **I3** — `User::delete()` emite o hook legado `\OC\User::preDelete` / `OC_User::pre_deleteUser` **antes** do evento tipado (`User.php:263-266`). Nenhum app do core instalado age nesse hook, mas um app de terceiros poderia fazer trabalho destrutivo antes da trava. Vale citar na documentação, junto com `files:transfer-ownership`.
- **I4** — Com o app User retention ativo, o bloqueio lança exceção dentro do job dele a cada execução. O app não está instalado aqui, então não deu para confirmar se o laço dele continua para as demais contas. O aviso do setup check (`ServiceAccountCheck.php:92`) e o grupo `bimcde-protegidos` (`ServiceAccountHardening.php:96`) são a mitigação certa.

---

## 2. Lixeira da obra

### M2 — Médio: cada listagem lê a lixeira inteira da conta de serviço (DoS autenticado e escalabilidade)

- Arquivos: `lib/Service/TrashGateway.php:63-73`, `lib/Service/ProjectTrashService.php:81-107`.
- Causa: `listTrashRoot(cde)` percorre o cache de `files_trashbin/files` da `cde` e `Trashbin::getExtraData` carrega **todas** as linhas de `oc_files_trash` da conta, de todas as obras. Depois o código filtra por prefixo, resolve o nome de exibição de cada linha e só então pagina (`array_slice`). Não há limite de taxa no controller.
- Exploração: qualquer líder de equipe de qualquer obra ISO pode repetir `GET /api/v1/projects/{id}/trash` em laço. Numa instância com muitas obras, cada chamada custa O(itens na lixeira da `cde`) em consultas e memória, mesmo que a equipe dele não tenha nada na lixeira.
- Correção sugerida: consultar `oc_files_trash` direto (`user = cde AND location LIKE '<prefixo>/%'`, com `escapeLikeParameter`, `ORDER BY timestamp DESC`, `LIMIT/OFFSET`) e só depois resolver os itens pelo `trashName`. Ou guardar a lista em cache por alguns segundos. Somar `#[UserRateLimit]` às duas rotas.

### B1 — Baixo: a correção de destino no `verify` pode sobrescrever um arquivo existente

- Arquivo: `lib/Service/ProjectTrashService.php:202-210`.
- Causa: `Node::move()` (`lib/private/Files/Node/Node.php:462-491`) não confere se o destino existe. `View::rename` sobre um arquivo existente o substitui, e o arquivo substituído não passa pela lixeira.
- Cenário: o core devolve o item para a raiz da `cde` (pasta pai sem permissão de criação, ou removida entre `prepareDestination` e `restoreItem`). Nesse intervalo um membro envia um arquivo novo com o mesmo nome na pasta de origem. O `verify` move o item restaurado por cima do arquivo novo, e há perda de dados.
- Correção sugerida: `if ($target->nodeExists($node->getName())) { $name = $target->getNonExistingName($node->getName()); }` antes do `move`, igual ao `getUniqueFilename` do core.

### B2 — Baixo: o job não revalida o status da obra

- Arquivo: `lib/Service/ProjectTrashService.php:143-158`. `requestRestore` recusa obra encerrada (`:118`), mas `performRestore` não repete essa checagem.
- Cenário: o líder pede a restauração, a obra é encerrada antes do cron rodar, e o job recria pastas e devolve o item ao WIP de uma obra encerrada.
- Correção sugerida: repetir `if ($project->getStatus() !== 'active') throw …CONFLICT` em `performRestore`.

### B3 — Baixo: o escopo vem do caminho textual, não da identidade da pasta da equipe ou da obra

- Arquivo: `lib/Service/ProjectTrashService.php:227-232` (prefixo = `wip/<código>`), enquanto a equipe é identificada por `wip_fileid` (share por fileid).
- Cenários:
  1. Quem tem permissão no WIP renomeia a pasta da equipe e cria outra com o nome do código. O líder passa a ver e restaurar itens que não eram da equipe, e deixa de ver os que eram.
  2. `ProjectService` sugere "mova a pasta" quando `BASE/<código>` já existe na `cde`. Depois disso, uma nova obra com o mesmo código herda na lixeira os itens excluídos sob aquele caminho na obra anterior (nomes de arquivos e autores ficam expostos ao novo administrador, que também pode restaurá-los).
- Correção sugerida: montar o prefixo a partir do caminho **atual** do `wip_fileid` da equipe e da raiz da obra (via `getFirstNodeById`). Filtrar também por `deletedAt >= createdAt` da obra e da equipe.

### B4 — Baixo: oráculo de existência e modo da obra antes da checagem de papel

- Arquivo: `lib/Service/ProjectTrashService.php:221-223`. A checagem `getMode() !== 'iso'` vem antes de `getRoles`, e o controller mapeia `INVALID` para 400 (`TrashApiController.php:129`).
- Exploração: qualquer usuário autenticado percorre ids em `GET /projects/{id}/trash`. A resposta 400 indica uma obra legada existente, e 403 indica uma obra ISO ou inexistente. O controller promete "mesma resposta (403)".
- Correção sugerida: verificar o papel primeiro e só depois o modo. Ou devolver `AccessDeniedException` para obra legada quando o chamador não é admin da obra.

### Informativos da lixeira

- **I5** — `TrashGateway.php:122`: `trashName` igual a `.` ou `..` não é recusado e resolve para `files_trashbin/files` ou `files_trashbin` no cache. Hoje isso é inofensivo, porque é preciso acertar o `fileId` dessas pastas e depois o caminho falha no `within`. Como defesa em profundidade, recuse `.`/`..` e exija o sufixo `.d<dígitos>`.
- **I6** — `RestoreTrashItemJob.php:35-38`: o reagendamento fora do CLI **não** cria laço apertado. Em modo AJAX ou webcron o core roda um job por requisição (`CronService::runWeb`). O `add` põe `last_checked = agora`, o que manda o job para o fim da fila, e em modo `cron` a web não roda jobs. Mas, sem `occ background:cron`, a restauração nunca acontece e o pedido ocupa vagas de job para sempre, sem aviso ao usuário. Sugestão: recusar o pedido na API (ou avisar no setup check) quando `backgroundjobs_mode` não for `cron`.
- **I7** — `TrashGateway.php:101-114`: no core (Activity, `admin_audit`) a restauração aparece como feita pela `cde`. A auditoria do app registra o ator real (`requestedBy`), o que basta. Detalhe menor: se o `setupForUser($previous)` dentro do `finally` lançar exceção, ela mascara a exceção original.

### Itens verificados e corretos

- IDOR/escopo: o cliente manda só `trashName` + `fileId`. O servidor exige item de raiz com os dois casando (`TrashGateway.php:121-131`) e revalida o caminho resolvido. Item fora do escopo e item inexistente recebem a mesma resposta 404. Só `Admin` (WIP inteiro da própria obra) e `TeamLead` (só abaixo de `wip/<equipe>`) têm acesso. Membro, leitor e não membro recebem 403, e obra legada recebe 400 (ver B4).
- Travessia: `normalize()` descarta segmentos vazios e recusa `.`/`..`. `within()` compara por segmento (`ELE/` não casa `ELE2/`). A própria `location` vem do banco gravada pelo core. Os códigos de obra e de equipe são ASCII (`CODE_PATTERN`), então a NFC só no caminho não abre desvio.
- `ensureFolder` no job: os segmentos vêm de um `loc` já validado como abaixo do prefixo e sem `..`, e a raiz da obra precisa existir (`projectRoot`). Não cria nada fora do WIP da obra ou da equipe.
- `verify`/`move`: o nó é localizado pelo `fileId` do item restaurado e só é movido para a pasta pai validada (ver B1 sobre sobrescrita).
- TOCTOU: o job revalida papel, equipe e escopo e reabre o item pelo par na hora de restaurar (a exceção é o status da obra, B2). A `location` no banco é imutável.
- Troca de sessão: só com `PHP_SAPI === 'cli'` (`cli-server` fica de fora). No cron a sessão é `Memory` (`CronService.php:88-95`) e é devolvida em `finally`. Não há vazamento para requisições web, porque o caminho web nunca chega a `restore`.
- Spam de pedidos: `IJobList::add` deduplica pelo hash dos argumentos, então há no máximo um job por item, por solicitante.
- Notificações vão só para o solicitante (`requestedBy`), em texto puro. O alerta de exclusão vai só aos admins.
- XSS: `TrashTab.vue` usa só interpolação `{{ }}` e props de texto. O `aria-label` passa por `t()`, que escapa o placeholder: o efeito é no máximo escape duplo cosmético, sem XSS. O Notifier usa assunto e mensagem já em texto puro.
- Resposta da API: só o caminho relativo à obra, `trashName`, `fileId`, tamanho, MIME, data e autor (uid e nome) da exclusão. Nenhum caminho da `cde` fora da obra é exposto.

---

## 3. Setup check de retenção (`ServiceAccountCheck::retentionPurgesForSpace`)

Está correto. Conferi contra `apps/files_trashbin/lib/Expiration.php::parseRetentionObligation`: `auto`, `D, auto`, `auto, D`, `auto,` e `, auto` ligam `canPurgeToSaveSpace`. Nesse caso `isExpired` devolve `true` para itens **de qualquer idade** quando falta espaço, e o texto do aviso está certo. `D1, D2` não liga a purga por espaço (só depois de D1 dias), e `disabled` desliga a expiração. A comparação diferencia maiúsculas e minúsculas, igual ao core. O padrão `auto` bate com o padrão do core. Não há impacto de segurança.

---

## Tratamento dos achados (agente principal)

| Achado | Situação |
|---|---|
| M1 liberação forjável pela API de configuração | **Corrigido**: a liberação é assinada com HMAC-SHA256 usando o `secret` do `config.php`; liberação sem assinatura ou com assinatura inválida é recusada (teste em `AccountDeletionLockTest`). Continua valendo a limitação documentada: quem desativa o app `bimcde` derruba a trava. |
| M2 listagem lê a lixeira inteira da conta | **Mitigado**: limite de requisições por usuário (30/min na listagem, 20/min no pedido de restauração). A consulta direta a `oc_files_trash` com filtro e paginação no banco fica como decisão pendente (tabela interna de outro app). |
| B1 `verify` podia sobrescrever | **Corrigido**: o destino usa `getNonExistingName`. |
| B2 job não revalidava o status da obra | **Corrigido**. |
| B3 escopo por caminho textual | **Aceito e documentado**: código da obra e da equipe são imutáveis no app; renomear a pasta fora do app invalida o escopo (nesse caso o item só aparece, se aparecer, ao administrador). |
| B4 modo checado antes do papel | **Corrigido**: o papel é verificado primeiro (403 para quem não participa). |
| I5 `trashName` `.`/`..` | **Corrigido**. |
| I1–I4, I6, I7 | Informativos, registrados; I6 (sem `occ background:cron` a restauração nunca roda) consta no runbook e no guia do administrador. |
