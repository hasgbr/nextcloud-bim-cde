# NC 35 — Lixeira da obra (etapa 1.10): `files_trashbin`, restauração como conta dona, veto de exclusão

> Pesquisa N3 sobre Nextcloud 35.0.3 (`files_trashbin` 2.0.0, `apps/files_trashbin/appinfo/info.xml` l.17). Todas as referências são `arquivo:linha` lidos nesta instância. Caminhos relativos a `/var/www/nextcloud` salvo indicação. Nada foi executado contra dados.
>
> **Resumo dos achados que mudam o desenho:**
> 1. Exclusão por membro num share da `cde` cria **dois itens**: o original na lixeira da `cde` e **uma cópia na lixeira do membro**, com as versões (§1.3).
> 2. A restauração do `files_trashbin` usa o **usuário da sessão PHP** (`OC_User::getUser()`), não o dono do item. `setVolatileActiveUser` **não basta**. `setUser` grava a sessão do líder. **Restaurar "como `cde`" numa requisição web não é seguro.** O caminho recomendado é um *job* em fila, como faz o `occ trashbin:restore` (§2.4).
> 3. `restoreItem` **não devolve falha** (o retorno de `Trashbin::restore` é descartado). Se a pasta pai sumiu, o item volta para a **raiz da home da `cde`**, fora da obra (§4).
> 4. Mover um item do WIP para fora do share (para a home do membro) apaga a origem **sem passar pela lixeira** (§5.6). Exclusões feitas pelo app na home da `cde` fora de uma sessão da `cde` também são **definitivas** (§5.3).

---

## 1. Onde vai parar o item excluído num share da conta `cde`

### 1.1 Caminho da exclusão
- O *wrapper* `OCA\Files_Trashbin\Storage` é aplicado a **todas** as montagens, inclusive à montagem do share na home do membro:
  - `Listener/EventListener.php` l.68–82 (`BeforeFileSystemSetupEvent` → `addStorageWrapper`);
  - legado: `Storage::setupStorage` l.154–175.
- `Storage::unlink`/`rmdir` (l.48–72) → `doDelete` (l.128–149). Só vai para a lixeira se:
  - o app estiver ativo para o usuário (l.129);
  - o item não for `.part` (l.130);
  - não houver o cabeçalho `X-NC-Skip-Trashbin: true` (l.131);
  - `shouldMoveToTrash` (l.78–108) retornar verdadeiro. Esse método dispara `MoveToTrashEvent`, em que qualquer listener pode desligar a lixeira para o nó (l.94–101). Depois exige `/<uid>/files/...` (l.103).
- Se o item pode ir para a lixeira, `doDelete` confere `isDeletable` (l.138) e chama `ITrashManager::moveToTrash` (l.142). Se ela devolver `false`, o arquivo é **apagado direto** (l.148).
- `TrashManager::moveToTrash` (`Trash/TrashManager.php` l.106–125) → `LegacyTrashBackend::moveToTrash` (`Trash/LegacyTrashBackend.php` l.243–263) → `Trashbin::move2trash($filesPath)` (l.253), com o caminho relativo à **view do usuário da sessão** (`Filesystem::getView()->getRelativePath`, l.251).

### 1.2 De quem é a lixeira
`Trashbin::move2trash` (`apps/files_trashbin/lib/Trashbin.php` l.232–429):
- `$user` = dono da raiz do *filesystem* da sessão (quem excluiu, ex. `ele1`) (l.234–235).
- `[$owner, $ownerPath] = getUidAndFilename($file_path)` (l.236). `getUidAndFilename` (l.88–112) usa `Filesystem::getOwner` → **`cde`** e reconverte o caminho pelo `fileid` na view `/<cde>/files` (l.102–109).
- O conteúdo vai para `/<cde>/files_trashbin/files/<nome>.d<timestamp>` (l.244, l.274, l.348).
- **A lixeira "principal" é a da conta dona (`cde`).**

### 1.3 Cópia na lixeira de quem excluiu (efeito colateral importante)
- Se `$user !== $owner` e `$ownerOnly === false` (padrão), `copyFilesToUser` (l.414–416, l.190–222) **copia** o item para `/<ele1>/files_trashbin/files/<nome>.d<mesmo timestamp>`. Também insere uma linha em `files_trash` com `user = ele1`, `location` relativo à home do `ele1` (caminho da montagem do share) e `deleted_by = ele1` (l.210–216).
  - A cópia só é feita se houver espaço livre no destino (l.202–207).
- **Versões** (`retainVersions`, l.454–473):
  - as versões da `cde` são **movidas** para a lixeira do **`ele1`** (l.463, l.469);
  - uma **cópia** delas fica na lixeira da `cde` (l.461, l.467).
- **Consequências:**
  - o membro guarda uma **cópia privada** do arquivo excluído (e das versões), que continua com ele depois de sair da equipe. Isso é um vazamento de confidencialidade em relação à obra;
  - a cópia consome a quota do membro;
  - se o membro restaurar a **própria** cópia (§4.5), o arquivo volta para dentro do share como **arquivo novo**, duplicando o que o líder ainda pode restaurar da lixeira da `cde`.

### 1.4 Metadados (`files_trash`)
- Esquema: `apps/files_trashbin/lib/Migration/Version1010Date20200630192639.php` l.30–67 e `Version1020Date20240403003535.php` l.21–31.
  - Colunas: `auto_id` (PK), `id` (nome do arquivo, sem o sufixo), `user`, `timestamp` (string), `location` (varchar **512**), `type`, `mime` e `deleted_by`.
  - Índices **não únicos** em `id`, `timestamp` e `user` (l.65–67).
- Linha inserida para a dona (l.309–315): `id = basename`, `timestamp`, **`location = dirname($ownerPath)`**, ou seja, relativo a `/<cde>/files`. Exemplo: `CDE/<CÓDIGO>/WIP/<EQUIPE>/sub`. Na raiz o valor é `.`, e `Helper::buildFileInfo` trata esse caso (l.113–117). Os campos `user = cde` e `deleted_by = ele1` (via `overwriteDeletedBy`, l.1284–1301, que só troca o valor em shares federados).
- Se a inserção no banco falhar, o item **não** vai para a lixeira e é **apagado** (l.331–343 → `Storage::doDelete` l.148).
- Só **itens de raiz** têm linha. Os filhos de uma pasta excluída herdam o local da pasta (`LegacyTrashBackend::mapTrashItem` l.187).

---

## 2. API para listar e restaurar itens de um usuário específico

### 2.1 Status das classes
| Símbolo | Onde | Público (OCP)? | Observação |
|---|---|---|---|
| `OCA\Files_Trashbin\Trash\ITrashManager` | `Trash/ITrashManager.php` l.14–54 | **Não**: namespace do app, mas com `@since 15` (e `getTrashRootItem` `@since 35`, l.39–41) | Alias registrado pelo app (`AppInfo/Application.php` l.49). É usado por apps de terceiros (ex.: groupfolders registra *backend*), mas **sem garantia de API OCP**. |
| `ITrashBackend` | `Trash/ITrashBackend.php` l.17–69 | Não (`@since 15`) | `getTrashNodeById` não tem `@since` (l.65–69). |
| `ITrashItem` | `Trash/ITrashItem.php` l.13–72 | Não (`@since 15`) | `getDeletedBy` `@since 30` (l.70). `getTitle` **sem** `@since` (l.72). |
| `TrashItem`, `TrashManager`, `LegacyTrashBackend` | `Trash/*.php` | Não; implementações | Não instanciar nem tipar. |
| `Trashbin::restore`, `Trashbin::move2trash`, `Helper::getTrashFiles` | `Trashbin.php`, `Helper.php` | Não; estáticos internos | **Não usar.** Dependem da sessão (§2.3). |
| `OCA\Files_Trashbin\Events\BeforeNodeRestoredEvent` / `NodeRestoredEvent` | `Trashbin.php` l.580–607 | Não (OCA) | O primeiro é abortável com `AbortedEventException` (l.583–587). |
| `OCP\IUserSession::setVolatileActiveUser` | `lib/public/IUserSession.php` l.52–60 | Sim (`@since 29`) | **Não afeta** `OC_User::getUser()` (§2.3). |
| `OCP\Files\ISetupManager` | `lib/public/Files/ISetupManager.php` l.26–59 | Sim (`@since 34`, `#[Consumable]`) | `setupForUser(IUser)` l.35, `tearDown()` l.42. |

### 2.2 Como obter com segurança (app de terceiros)
- **Não** injetar `ITrashManager` no construtor de classes que o DI resolve sempre (controller, listener). Com o `files_trashbin` desativado, o *namespace* `OCA\Files_Trashbin` não é carregado e a injeção falha.
- Encapsular num serviço do app (`TrashGateway`) que resolve tudo de forma preguiçosa:
  - `IAppManager::isEnabledForUser('files_trashbin', $cde)`;
  - `interface_exists(ITrashManager::class)`;
  - `\OCP\Server::get(ITrashManager::class)` dentro de `try/catch (ContainerExceptionInterface)`.
- Se o app estiver desligado, o serviço devolve "lixeira indisponível". O setup check já alerta isso (`lib/SetupCheck/ServiceAccountCheck.php` l.101–105).
- `getTrashRootItem` só existe no 35. O próprio `TrashManager` faz *fallback* com `method_exists` nos *backends* (l.45–56). No nosso lado basta exigir NC ≥ 35 no `info.xml`, ou testar `method_exists($manager, 'getTrashRootItem')`.
- Tipar só pelas interfaces (`ITrashManager`, `ITrashItem`) e marcar no código que são **API de app, não OCP**: revisar a cada versão maior.

### 2.3 Por que a restauração depende da sessão
- `LegacyTrashBackend::restoreItem` (l.227–229) chama `Trashbin::restore($item->getTrashPath(), $item->getName(), $timestamp)`. **O usuário do item não é passado.**
- `Trashbin::restore` (l.529–619) usa `$user = OC_User::getUser()` (l.530) e `new View('/' . $user)` (l.534). O mesmo vale para `restoreVersions` (l.634).
- `OC_User::getUser()` lê `ISession::get('user_id')` (`lib/private/legacy/OC_User.php` l.299–306).
  - `Session::setVolatileActiveUser` só troca `$this->activeUser` (`lib/private/User/Session.php` l.167–169).
  - `Session::setUser` grava `user_id` na sessão (l.152–159), e `Internal::set`/`CryptoSessionData::set` **reabrem e persistem** a sessão mesmo depois de fechada (`lib/private/Session/Internal.php` l.78–84; `CryptoSessionData.php` l.88–100).
- **Consequência:**
  - numa requisição do líder, `restoreItem` de um item da `cde` **busca o item na lixeira do líder**. Se o líder foi quem excluiu, existe lá a cópia com o mesmo nome e timestamp (§1.3), e **ela** é restaurada para a home do líder;
  - trocar para `setUser(cde)` numa requisição web grava `user_id=cde` na sessão do navegador do líder. Requisições paralelas do líder veriam a sessão como `cde` (escalada de privilégio), e uma falha fatal antes do `finally` deixaria a sessão trocada. **Proibido.**
- **Listar** não depende da sessão: `LegacyTrashBackend::listTrashRoot` (l.206–209) → `Helper::getTrashFiles('/', $uid)` (`Helper.php` l.30–54) usa `new View('/<uid>/files_trashbin/files')` e `Trashbin::getExtraData($uid)` (l.120–135). Funciona na requisição do líder, desde que o FS da `cde` esteja montado (`ServiceAccount::folder()` → `getUserFolder`, `lib/Service/ServiceAccount.php` l.56–58).

### 2.4 Forma recomendada (mais estável)
- **Listar (síncrono, na requisição):**
  ```php
  /** @return ITrashItem[] */
  ITrashManager::listTrashRoot(IUser $user): array          // Trash/ITrashManager.php l.32; TrashManager.php l.32–40 (ordem: mais recente primeiro)
  ITrashItem::getOriginalLocation(): string                 // "CDE/<CÓDIGO>/WIP/<EQ>/sub/arq.ifc" (relativo a /cde/files)
  ITrashItem::getDeletedTime(): int                         // timestamp
  ITrashItem::getName(): string                             // nome sem o sufixo .d<ts>
  ITrashItem::getTrashPath(): string                        // "/arq.ifc.d<ts>" (raiz)
  ITrashItem::isRootItem(): bool                            // TrashItem.php l.352–354
  ITrashItem::getId(): int                                  // fileid do item na lixeira (Helper.php l.110)
  ITrashItem::getDeletedBy(): ?IUser                        // @since 30
  ITrashItem::getSize(), getMimetype(), getType()           // FileInfo
  ```
  Uso: `$items = $tm->listTrashRoot($serviceAccount->user())`, depois filtro em PHP (§3).
- **Localizar 1 item (para restaurar):**
  ```php
  ITrashManager::getTrashRootItem(IUser $user, string $name): ?ITrashItem   // l.41; $name = "<nome>.d<ts>" (nome do cache)
  ```
  `LegacyTrashBackend::getTrashRootItem` (l.211–217) → `Helper::getTrashFile` (l.56–78). Observação: essa função ainda carrega `getExtraData` da `cde` inteira (l.70).
- **Restaurar (assíncrono, como `cde`):** `ITrashManager::restoreItem(ITrashItem $item)` (`ITrashBackend.php` l.44; `TrashManager.php` l.72–74), **dentro de um `OCP\BackgroundJob\QueuedJob`** do app que reproduz o padrão do core `occ trashbin:restore`:
  - `ISetupManager::tearDown()` → `setupForUser($cde)` → `IUserSession::setUser($cde)` (`apps/files_trashbin/lib/Command/RestoreAllFiles.php` l.156–158), depois `restoreItem` (l.191);
  - num processo de *cron*, a sessão é de memória e não vaza;
  - no `finally`: `setUser(null)` e `tearDown()`;
  - `setUser` não dispara eventos de login, então não colide com `ProtectedAccountLoginListener` (que escuta `BeforeUserLoggedIn*`/`UserLoggedIn*`, `lib/Listener/ProtectedAccountLoginListener.php` l.21–24).
- **Não usar:**
  - `Trashbin::restore` direto;
  - restauração "manual" com `Node::move` da pasta `files_trashbin` (deixa a linha órfã em `files_trashbin` e as versões para trás);
  - `getTrashNodeById` (devolve `Node`, não `ITrashItem`).

---

## 3. Filtro por obra e equipe; IDOR; ID do item

### 3.1 Filtro
- A raiz da obra ISO na home da `cde` é `CDE/<CÓDIGO>` (`ProjectService::BASE_FOLDER`, `lib/Service/ProjectService.php` l.58). Para obra legada vale `project.rootPath` (`StructureBuilder::projectRoot`, `lib/Service/StructureBuilder.php` l.126–135).
- O WIP de uma equipe é `<raiz>/<template.wip>/<CÓDIGO_EQ>` (`StructureBuilder::relativePathFor` l.115; `template.wip = "WIP"` em `lib/Resources/templates/iso-ptbr.json` l.5 e `iso-en.json` l.5).
- Prefixo esperado: `P = "CDE/<CÓDIGO>/WIP/<EQ>"`, sem barra final. Regra:
  ```
  $loc = normalizar(ltrim($item->getOriginalLocation(), '/'))   // NFC, sem "./", sem "//"
  aceitar se $item->isRootItem() && ($loc === P || str_starts_with($loc, P . '/'))
  ```
  - Comparar **por segmento**, com a barra, para que `EQ1` não aceite `EQ10`.
  - Rejeitar `..` em qualquer segmento.
  - O próprio `P` (a pasta da equipe excluída inteira) só deve ser listado para admin do CDE.
- Os códigos de obra e de equipe têm de ser **imutáveis**. Se a pasta da obra for renomeada ou movida, os itens antigos deixam de casar com o prefixo. Nesse caso, mostrar só ao admin, num filtro "sem obra".
- **Custo:**
  - `listTrashRoot(cde)` lê o cache inteiro de `files_trashbin/files` da `cde` e **todas** as linhas `files_trash` da `cde` (`Helper.php` l.41–48; `Trashbin.php` l.120–135). Esse volume é o de todas as obras;
  - recomendação: aceitar o custo na 1.10, com paginação no servidor e limite de exibição;
  - se ficar lento, a alternativa é uma consulta somente-leitura em `files_trash` (`user = cde AND location LIKE 'CDE/<CÓD>/WIP/<EQ>%'`). É **tabela interna de outro app**, sem garantia de esquema. **Decisão a escalar.**

### 3.2 Autorização (anti-IDOR)
- Nunca aceitar do cliente o caminho, o usuário dono ou o `trashPath` como fonte de verdade. O cliente envia `projectId`, `teamCode` (opcional para o admin) e o **identificador** do item.
- No servidor:
  1. carregar a obra e o papel do chamador (`Role::TeamLead` / `Role::Admin`, `lib/Model/Role.php` l.18–28);
  2. derivar `P` do papel. O líder recebe **apenas** as equipes que lidera, nunca um `teamCode` arbitrário;
  3. resolver o item por `getTrashRootItem(cde, $trashName)`;
  4. **revalidar** o prefixo com o item resolvido, não com o pedido;
  5. conferir `getId() === $fileId`;
  6. só então enfileirar.
- O *job* repete os passos 3–5 antes de restaurar (TOCTOU: o item pode ter expirado, sido restaurado ou trocado de dono).
- Rejeitar itens não-raiz (`isRootItem() === false`). O motivo está em §4.2.

### 3.3 Identificador estável e colisões
- **Nome na lixeira** `<nome>.d<ts>` (`Trashbin::getTrashFilename` l.1241–1256; truncado no meio se tiver mais de 250 caracteres) é a chave usada pelo próprio core (`getTrashRootItem`).
- **`fileid`**: `move2trash` faz `moveFromStorage` + `renameFromStorage` no mesmo *storage* da home (l.348–350), o que **preserva o fileid**. O `ITrashItem::getId()` é estável enquanto o item estiver na lixeira e coincide com o fileid original.
- **ID proposto na API:** o par `{trashName, fileId}`. O servidor exige que os dois casem.
- **Colisão (verificada no código, não reproduzida):**
  - o *lock* só desambigua exclusões **concorrentes** do mesmo nome no mesmo segundo, somando +1 s ao timestamp (l.277–291);
  - duas exclusões **sequenciais** no mesmo segundo de arquivos com o **mesmo nome** em pastas diferentes (ex.: `modelo.ifc` de duas equipes) pegam o mesmo `trashPath`. Nesse caso `move2trash` **apaga o conteúdo anterior da lixeira** (l.296–298) e insere uma segunda linha `(id, timestamp, user)` igual, porque os índices não são únicos;
  - `getExtraData` indexa por `[id][timestamp]` (l.128) e a última linha vence. Resultado: **perda do primeiro item e local trocado**;
  - risco baixo, mas real em exclusões em massa. Não há mitigação limpa pelo app. Registrar como risco conhecido do core.

---

## 4. Efeito da restauração

### 4.1 Destino
- `Trashbin::restore` lê `location` de `files_trash` (`getLocation`, l.145–162; l.537–538).
- Se `files/<location>` não existir ou não permitir criação, **`location` vira `''`, ou seja, a raiz da home do usuário da sessão** (l.542–548).
- Com a `cde`, o arquivo vai para `/cde/files/<nome>`, **fora da obra** e invisível para membros.
- **Mitigação no *job*:**
  - antes de restaurar, garantir a pasta pai dentro de `P`, recriando os segmentos que faltam como `cde` (`StructureBuilder::ensureFolder`, l.60). Os segmentos são os de `dirname(getOriginalLocation())`, todos sob `P`;
  - depois de restaurar, **verificar** que o nó está sob `P`. Se não estiver, mover para dentro de `P` e registrar.

### 4.2 Item dentro de pasta excluída (não-raiz)
- Para itens não-raiz `restoreItem` passa `timestamp = null` (`LegacyTrashBackend.php` l.228). Aí `restore` **não procura `location`** (l.537), e o item volta para a **raiz da home**.
- Por isso, **não permitir** restauração parcial na 1.10: restaurar a pasta raiz inteira.

### 4.3 Nome já existente
- `getUniqueFilename` (l.1143–1167) gera `nome (restored).ext`, `nome (restored 2).ext`, …
- A palavra *restored* é traduzida pelo L10N do `files_trashbin` (l.1146). No *job* de *cron* usa o idioma padrão da instância.
- Nada é sobrescrito.

### 4.4 Permissões, espaço e eventos
- O código exige `isCreatable` no destino (l.563–565) e espaço livre (l.575–578, `NotEnoughSpaceException`). A `cde` tem quota `none` (setup check, `ServiceAccountCheck.php` l.106–108).
- A máscara do app só se aplica a *storages* compartilhados (`lib/Listener/FileSystemSetupListener.php` l.44–56). A home da `cde` não é mascarada.
- Depois da restauração, os membros voltam a ver o item com as permissões do share de `WIP/<EQ>`.
- `BeforeNodeRestoredEvent` pode abortar (l.580–591). O `SyncLivePhotosListener` do core escuta esse evento (`AppInfo/Application.php` l.65).
- Em caso de aborto ou de origem inexistente, `restore` devolve `false` (l.557–559, l.589–591). Mas **`LegacyTrashBackend::restoreItem` descarta o retorno** (l.227–229, sem `return`). O *job* **deve conferir** que o item saiu da lixeira (`getTrashRootItem(...) === null`) e que o destino existe.
- As versões voltam da lixeira **da `cde`** (`restoreVersions`, l.632–664), ou seja, da cópia mantida em l.461/467. A linha em `files_trash` é removida (l.611–613).

### 4.5 Ator na Activity e na auditoria
- **Activity:**
  - o app escuta o *hook* `post_restore` (`apps/activity/lib/AppInfo/Application.php` l.180 → `FilesHooks::fileRestore` l.121–123, tipo `restored_self` / `restored_by`);
  - o ator é o usuário da `IUserSession` (`apps/activity/lib/CurrentUser.php` l.25–34). No *job*, o ator é **`cde`**: os membros verão "cde restaurou X".
- **admin_audit:** `post_restore` → `Actions/Trashbin::restore` (`apps/admin_audit/lib/AppInfo/Application.php` l.220; `Actions/Trashbin.php` l.18–22), também com o ator da sessão (`cde`).
- **O ator real (líder ou admin) só fica registrado se o app gravar.** Registrar no `AuditService` dois eventos:
  - `trash.restore.requested` (ator real, `projectId`, `teamCode`, `trashName`, `fileId`, local original);
  - `trash.restore.done` / `failed`.
- Opcional: publicar uma Activity própria do app com o ator real (ver `nc35-notifications-activity.md`).

### 4.6 Restauração pelo próprio membro (cópia na lixeira dele)
- O membro pode restaurar a cópia (§1.3) pela lixeira pessoal. O local é relativo à home dele, ou seja, o caminho da montagem do share.
- Se a montagem ainda existir, o arquivo entra no WIP **como arquivo novo** (fileid novo). Se o membro saiu da equipe, o arquivo vai para a raiz da home dele.
- Opções, que são **decisão de produto**:
  - (a) listener de `BeforeNodeRestoredEvent` (abortável, l.583–587) que veta a restauração **por não-`cde`** quando o destino é montagem de obra;
  - (b) limpeza periódica das cópias de itens de obra nas lixeiras de membros via `ITrashManager::removeItem`. `LegacyTrashBackend::removeItem` usa o uid do item, não a sessão (l.233–239; `Trashbin::delete` l.745–760). O comportamento sem sessão do membro é **a verificar em teste**;
  - (c) aceitar.
- A alternativa de suprimir a cópia não existe isoladamente: `MoveToTrashEvent::shouldMoveToTrashBin(false)` desliga a lixeira **toda** para o nó (`Storage.php` l.94–101).

---

## 5. Veto de exclusão (`BeforeNodeDeletedEvent` + `AbortedEventException`)

### 5.1 O aborto é limpo?
- `HookConnector::delete` (`lib/private/Files/Node/HookConnector.php` l.105–118): `catch (AbortedEventException)` → `$arguments['run'] = false` + *log* de aviso.
- `View::basicOperation` (`lib/private/Files/View.php` l.1202–1293):
  - toma um *lock* compartilhado (l.1215);
  - roda os *pre-hooks* (l.1218);
  - com `$run === false`, **não chama o *storage*** (l.1220): não move para a lixeira, não mexe em versões, não chama `removeUpdate` no cache (l.1246–1248);
  - não roda *post-hooks* (l.1276–1280);
  - libera o *lock* (l.1288–1290) e devolve `null` (l.1292).
- `View::unlink`/`rmdir` (l.687–705, l.311–325) só limpam o cache "fantasma" se o arquivo **não** existir (l.323), e aqui ele existe.
- Pré-hooks dos outros apps:
  - `files_versions` só **marca em memória** (`FileEventsListener::pre_remove_hook` l.410–417; `Storage::markDeletedFile` l.231–236). A remoção real só ocorre em `NodeDeletedEvent` (l.387–405), que não é disparado;
  - `Trashbin::handle` só faz *scan* (`Trashbin.php` l.1304–1308, l.72–78).
- **Conclusão: o veto não deixa lixeira, versões ou cache inconsistentes.** Ficam só entradas em memória até o fim da requisição.
- Resposta WebDAV: 403 sem mensagem (já documentado em `nc35-security-1.9.md` §6.1).

### 5.2 Quando o evento NÃO é disparado
- Os *hooks* da `View` só são emitidos se o caminho estiver sob a raiz do *filesystem* da sessão (`View::shouldEmitHooks` l.1309–1329).
- Apagar a **raiz de uma montagem** (o membro apagando a pasta do share na própria home) vira `removeMount`, ou seja, "sair do share" (l.243–270). Não há `BeforeNodeDeletedEvent` e nada é apagado no servidor.
- **Expiração da lixeira:**
  - `Trashbin::expire`/`deleteExpiredFiles` (l.912–925, l.985–1025) roda no *job*/`IBus`, sem sessão;
  - apaga nós sob `/<uid>/files_trashbin`, que ficam fora de `/<uid>/files`;
  - **não dispara o evento.** Esvaziar a lixeira pessoal também não.

### 5.3 Distinguir "membro no WIP" de operações internas
- As operações do app na home da `cde` feitas numa requisição de admin/líder ou em *cron* (via `IRootFolder->getUserFolder('cde')`) **não disparam** `BeforeNodeDeletedEvent`, porque o caminho `/cde/files/...` fica fora da raiz da sessão (l.1323–1329).
- `Node::delete` só emite os *hooks* legados `\OC\Files::preDelete` / `GenericEvent` (`lib/private/Files/Node/Folder.php` l.412–423; `Node.php` l.102–119), não o evento tipado.
- **Atenção:** pelo mesmo motivo, essas exclusões internas **não vão para a lixeira**:
  - `LegacyTrashBackend::moveToTrash` não consegue relativizar o caminho (`getRelativePath` → `null`, `View.php` l.140–163);
  - `$result = false` (`LegacyTrashBackend.php` l.251–256), e o *wrapper* apaga direto (`Storage.php` l.148).
  - Isso é relevante para compensações e para a fase 5: **é exclusão definitiva**.
- Regras do listener, que só intervém quando **todas** valem:
  1. `IUserSession::getUser()` não é nulo e **não** é a `cde`;
  2. `Compensation::isRollingBack() === false` (`lib/Service/Compensation.php` l.67–69) e nenhuma *flag* de "operação interna" ligada. Um contador estático, como o de `Compensation`, deve envolver as cópias e movimentações da fase 5 que rodam como sessão;
  3. o nó (pelo `fileId`; `getOwner()->getUID() === cde`) está no WIP de uma obra. Usar `FileContextService` (`lib/Service/FileContextService.php` l.105–125, `classifyIso` → `['wip', <EQ>]`);
  4. o chamador **não** é líder daquela equipe nem admin do CDE;
  5. o nó é pasta e tem mais de N itens (§5.4).

### 5.4 Contar itens de uma pasta de forma barata
- Não há contagem recursiva pronta na OCP. `Folder::getSize()` é barato (cache), mas mede bytes.
- A implementação concreta de `ISearchQuery` é privada (`lib/private/Files/Search/SearchQuery.php` l.17). A interface pública é `lib/public/Files/Search/ISearchQuery.php` (`@since 12`).
- **Recomendado:** busca em largura com parada antecipada usando `ICache::getFolderContentsById(int $fileId)` (`lib/public/Files/Cache/ICache.php` l.87). Uma consulta por pasta visitada, interrompida ao passar de N.
  - O custo é limitado por N e independe do tamanho da árvore.
  - O *storage* e o cache vêm de `$node->getStorage()->getCache()`. No share, o cache é o da origem (mesmo `fileid`).
- Alternativa, mais rápida mas acoplada ao core: consulta somente-leitura em `filecache` com `path LIKE` e `LIMIT N+1`. Não recomendada.

### 5.5 Dá para oferecer "impedir exclusão de pastas com mais de N itens por membros (só líderes)"?
**Sim, tecnicamente**, com limites:
- **É contornável:**
  - selecionar os arquivos e excluir em lote gera um `DELETE` por item, e cada um passa;
  - excluir subpastas menores também passa;
  - o veto reduz acidentes, mas não protege contra intenção.
- **Mensagem:** WebDAV devolve 403 sem texto (`apps/dav/lib/Connector/Sabre/File.php` l.549–551; `Directory.php` l.317–319). A UI web mostra erro genérico.
- **Cliente desktop:**
  - depois de um 403 no `DELETE`, a tendência é **baixar de novo** a pasta apagada localmente. Em pastas BIM grandes isso custa banda e tempo;
  - o cliente pode repetir a tentativa a cada sincronização e mostrar erro persistente até o usuário "restaurar";
  - **não verificável localmente** (depende da versão do cliente): confirmar no teste #4 da 1.10.
- **Recomendação:** oferecer como **opção por obra, desligada por padrão**, com N configurável (ex.: 200). Documentar o efeito no cliente desktop. Na fase 1.10, a "Lixeira da obra" é a proteção principal, e o veto é complementar.

### 5.6 Brecha: mover para fora do WIP
- Mover entre *storages* (do share para a home do membro) desliga a lixeira na origem: "the fallback for moving between storage involves a copy+delete, we don't want to trigger the trashbin" (`Storage.php` l.181–204).
- O item **some da obra sem ir para a lixeira da `cde`** e fica só na home do membro.
- Para fechar a brecha seria preciso vetar em `BeforeNodeRenamedEvent` (abortável, `HookConnector.php`; ver `nc35-security-1.9.md` §6.1) quando a origem está no WIP e o destino fora da obra. **Decisão a escalar**, porque muda o comportamento para os membros.

---

## 6. `user_retention` (App Store)
- **Não instalado:** `apps/user_retention` e `custom_apps/user_retention` não existem nesta instância.
- Não há documentação local do app: `config/config.sample.php` não o menciona, e o repositório só o cita em `nc35-security-1.9.md` §4.5 e em `ServiceAccountCheck.php` l.92.
- O nome da chave de configuração do grupo excluído é **não verificável**.
- O que se sabe sem o app:
  - o setup check detecta o app (`IAppManager::isEnabledForAnyone('user_retention')`, já em `ServiceAccountCheck.php` l.92) e pede confirmação manual de que o grupo protegido está excluído;
  - a conta `cde` precisa ficar fora de qualquer política de remoção por inatividade, porque ela **nunca faz login** (bloqueio da 1.9).

## 7. Expiração da lixeira e das versões da conta dona

### 7.1 Confirmação de `nc35-security-1.9.md` §4.4
Confirmado:
- chaves de sistema `trashbin_retention_obligation` (`apps/files_trashbin/lib/Expiration.php` l.36) e `versions_retention_obligation` (`apps/files_versions/lib/Expiration.php` l.37), ambas com padrão `auto`;
- **sem exclusão por usuário**;
- `trashbin_size` por usuário/app (`Trashbin.php` l.431–444).

### 7.2 Complemento
- **`auto` permite apagar "para liberar espaço" a qualquer idade:**
  - com `quotaExceeded`, `isExpired` devolve `true` antes de olhar a idade (trashbin `Expiration.php` l.67–70; versões l.72–75);
  - `canPurgeToSaveSpace = true` em `auto`, `D, auto` e `auto, D` (trashbin l.140–154; versões l.172–186);
  - só **`D1, D2`** desliga a purga por espaço (trashbin l.155–165; versões l.187–197).
- **Para a `cde` (quota `none`):**
  - o limite da lixeira é o espaço livre da partição (`calculateFreeSpace` l.863–871, l.889–890), então a purga por espaço só ocorre com o disco cheio;
  - com `trashbin_size` definido, o limite passa a ser esse valor (l.858–861), e um valor pequeno esvazia a lixeira das obras.
- **Valores recomendados (a confirmar com o usuário):**
  - `trashbin_retention_obligation => '90, 365'`: mínimo de 90 dias, apaga obrigatoriamente depois de 365, sem purga por espaço;
  - `versions_retention_obligation => '90, auto'` se o espaço for limitado. Se o controle documental exigir histórico longo, usar `'365, 730'` ou `'disabled'`;
  - **não** definir `files_trashbin trashbin_size` para a `cde` (`IUserConfig`) nem no `appconfig`;
  - manter `files_trashbin background_job_expire_trash = true` e `files_versions background_job_expire_versions = yes` para que o `D2` se cumpra.
- **Setup check:**
  - hoje `retentionTooShort` aceita `auto` (`ServiceAccountCheck.php` l.150–160);
  - sugerir um `info` quando o valor for `auto` ou `D, auto` ("purga por espaço permitida");
  - sugerir um `warning` quando `D2 < D1` (o core iguala `D2` a `D1`, trashbin l.159–161).

---

## 8. Tabela-resumo

| Item | Evidência | Conclusão |
|---|---|---|
| Lixeira de exclusão em share da `cde` | `Trashbin.php` l.234–236, l.88–112, l.309–315 | Item na lixeira da **`cde`**, `location` relativo a `/cde/files`, `deleted_by` = membro |
| Cópia para quem excluiu | `Trashbin.php` l.414–416, l.190–222; versões l.454–473 | O membro guarda uma cópia (e versões) na lixeira pessoal: risco de confidencialidade e duplicação |
| Metadados | `Version1010…php` l.30–67; `Version1020…php` l.21–31 | `files_trash(id, user, timestamp, location[512], deleted_by)`, índices não únicos, linha só para itens de raiz |
| API de listagem | `ITrashManager.php` l.32/41; `LegacyTrashBackend.php` l.206–217; `Helper.php` l.30–78 | `listTrashRoot(IUser)` e `getTrashRootItem(IUser, string)` funcionam para qualquer uid; API do app, não OCP |
| API de restauração | `LegacyTrashBackend.php` l.227–229; `Trashbin.php` l.529–534; `OC_User.php` l.299–306 | Depende da sessão PHP; `setVolatileActiveUser` não serve; usar *job* com `setupForUser` + `setUser` (`RestoreAllFiles.php` l.156–158) |
| Falha silenciosa | `LegacyTrashBackend.php` l.227–229; `Trashbin.php` l.557–559, l.589–591 | Retorno descartado; verificar depois |
| Pasta pai ausente | `Trashbin.php` l.542–548 | Volta para a raiz da `cde`; recriar o pai antes e verificar depois |
| Item não-raiz | `LegacyTrashBackend.php` l.228; `Trashbin.php` l.537 | Volta para a raiz; não permitir |
| Nome existente | `Trashbin.php` l.1143–1167 | `nome (restored).ext`; nada é sobrescrito |
| ID estável | `Trashbin.php` l.1241–1256; l.348–350; `Helper.php` l.110 | `{trashName, fileId}` |
| Colisão | `Trashbin.php` l.277–298; índices não únicos | Mesmo nome no mesmo segundo, em sequência, apaga o item anterior (core) |
| Ator na Activity/auditoria | `activity/.../Application.php` l.180; `CurrentUser.php` l.25–34; `admin_audit/.../Application.php` l.220 | O ator registrado é a `cde`; o app precisa auditar o ator real |
| Veto de exclusão | `HookConnector.php` l.105–118; `View.php` l.1215–1292; `FileEventsListener.php` l.387–417 | Aborto limpo, sem efeito em lixeira, versões ou cache; WebDAV 403 |
| Operações internas e expiração | `View.php` l.1309–1329, l.140–163; `Trashbin.php` l.912–1025 | Não disparam o evento; exclusões internas fora da sessão da `cde` **não vão para a lixeira** |
| Contagem barata | `ICache.php` l.87 | BFS com parada em N |
| Mover para fora do WIP | `Storage.php` l.181–204 | Sai da obra sem lixeira: brecha |
| `user_retention` | ausente em `apps/` e `custom_apps/` | Chave não verificável |
| Retenção | `Expiration.php` (trashbin l.36, l.67–70, l.124–165; versions l.37, l.72–75, l.172–197); `Trashbin.php` l.857–894 | `auto` permite purga por espaço; recomendar `D1, D2` |

## 9. Recomendação de desenho

### 9.1 Classes
- **`Service/TrashGateway`**: encapsula `ITrashManager`, com resolução preguiçosa e checagem do app (§2.2).
  - `list(IUser $owner): ITrashItem[]`
  - `find(IUser $owner, string $trashName, int $fileId): ?ITrashItem`
- **`Service/ProjectTrashService`**:
  - `listFor(Project $p, IUser $caller, ?string $teamCode, int $limit, int $offset): array`. Calcula os prefixos permitidos pelo papel, filtra, mapeia para DTO (`trashName`, `fileId`, `name`, `originalPath` relativo à obra, `deletedAt`, `deletedBy` (uid e nome de exibição), `size`, `mime`, `type`, `teamCode`);
  - `requestRestore(Project $p, IUser $caller, string $trashName, int $fileId): string`. Autoriza, revalida, audita `requested` e enfileira o *job*; devolve o id do pedido.
- **`BackgroundJob/RestoreTrashItemJob extends OCP\BackgroundJob\QueuedJob`**. Argumentos: `projectId`, `teamCode`, `trashName`, `fileId`, `requestedBy`. Passos:
  1. `tearDown`, `setupForUser(cde)`, `setUser(cde)`;
  2. revalidar o item;
  3. garantir o pai sob `P`;
  4. `restoreItem`;
  5. verificar o destino e a saída da lixeira; mover para `P` se necessário;
  6. auditar `done`/`failed`;
  7. notificar o solicitante;
  8. no `finally`: `setUser(null)` e `tearDown`.
- **`Listener/WipDeleteGuardListener`** (opcional, por obra, desligado por padrão): `BeforeNodeDeletedEvent`, regras §5.3, contagem §5.4, `throw new AbortedEventException`.
- **`Listener/MemberTrashRestoreGuard`** (opcional): `BeforeNodeRestoredEvent`, §4.6(a).

### 9.2 Rotas OCS internas (padrão do `ProjectApiController`, `#[ApiRoute]` + `#[NoAdminRequired]`)
- `GET /api/v1/projects/{id}/trash?team=<EQ>&limit=&offset=` → lista (DTO acima). Sem `team`, devolve todas as equipes permitidas ao chamador.
- `POST /api/v1/projects/{id}/trash` com `{trashName, fileId}` → `202 Accepted` e `{requestId}`.
- Opcional: `GET /api/v1/projects/{id}/trash/requests/{requestId}` para acompanhar o pedido.
- **Exclusão definitiva pela UI: não oferecer na 1.10.**

### 9.3 Autorização por papel
| Papel | Listar | Restaurar |
|---|---|---|
| Admin do CDE (`Role::Admin`) e admin do NC | todo o WIP da obra, incluindo a pasta da equipe inteira e itens "sem obra" | sim |
| Líder de equipe (`Role::TeamLead`) | só `WIP/<EQ>` das equipes que lidera, pelo vínculo vigente | sim, só itens de raiz da sua equipe |
| `Lead`/`Appointing` | escalar (ver lista abaixo) | escalar |
| Membro, leitor | não | não |

- Toda decisão é tomada no servidor a partir do item resolvido (§3.2).
- Resposta 404 genérica para item fora do escopo, para não revelar existência.

## 10. Escalar ao usuário
1. **Restauração assíncrona via *cron*** (latência de até o intervalo do *cron*; exige `backgroundjobs_mode = cron`), em vez de trocar a sessão na requisição. A troca na requisição é insegura (§2.3).
2. **Cópias nas lixeiras pessoais dos membros** (§1.3/§4.6): aceitar, vetar a restauração pelo membro (`BeforeNodeRestoredEvent`) e/ou limpar periodicamente.
3. **Ler `files_trash` diretamente** se `listTrashRoot(cde)` ficar lento (tabela interna de outro app).
4. **Veto de exclusão de pastas com mais de N itens:** oferecer como opção por obra, desligada por padrão, ciente de que é contornável e dos efeitos no cliente desktop.
5. **Brecha de mover para fora do WIP** sem passar pela lixeira (§5.6): vetar em `BeforeNodeRenamedEvent`?
6. **Exclusões internas do app na home da `cde`** (compensações, fase 5) são **definitivas** fora da sessão da `cde` (§5.3). Aceitar ou executar essas operações num *job* como `cde`.
7. **Valores de retenção** (`'90, 365'` para a lixeira; versões conforme a política documental) e o ajuste do setup check para avisar sobre `auto`.
8. **Papéis `Lead`/`Appointing`**: podem ver ou restaurar a lixeira de todas as equipes?
9. **Risco de colisão do core** (mesmo nome no mesmo segundo): só registrar, ou abrir *issue* no upstream.
