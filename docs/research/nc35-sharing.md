# NC 35 — Compartilhamentos nativos (camada 1)

- **Versão lida:** Nextcloud Server 35.0.3 (`/var/www/nextcloud`)
- **Etapa:** 0.4 · **Usado em:** 1.3 (criação de obra), 1.9 (obra sensível), 1.10 (conta dona)

## 1. API pública `OCP\Share\IManager`

Interface: `lib/public/Share/IManager.php`. Implementação: `lib/private/Share20/Manager.php`.

| Método (interface) | Linha na interface | Linha na impl. | Uso no app |
|---|---|---|---|
| `newShare(): IShare` | l.276 | l.1790 | criar o objeto |
| `createShare(IShare): IShare` | l.32 | l.529 | shares de grupo da obra |
| `updateShare(IShare, bool $onlyValid = true): IShare` | l.44 | l.682 | mudar permissões (ex.: obra encerrada) |
| `deleteShare(IShare): void` | l.61 | l.1191 | compensação e repair |
| `moveShare(IShare, string $recipientId): IShare` | l.94 | l.1232 | alvo por usuário (R-07) |
| `getSharesBy(uid, type, ?Node, reshares, limit, offset, onlyValid)` | l.121 | l.1298 | repair / consistency |
| `getSharedWith(uid, type, ?Node, limit, offset)` | l.135 | l.1391 | conferir o que um membro recebe |
| `getAccessList(Node, recursive, currentAccess)` | l.268 | — | `bimcde:access:check` |
| `shareWithGroupMembersOnly(): bool` | l.379 | l.1897 | setup check / guia (R-10) |
| `sharingDisabledForUser(?string): bool` | l.485 | l.2005 | diagnóstico |

`deleteFromSelf()` (l.1214) e `restoreShare()` (l.1224) existem na implementação. São o "sair do compartilhamento" do usuário; o repair deve detectar esse caso via `ShareDeletedFromSelfEvent`.

### Montagem de um share de grupo (sequência)

```php
$share = $shareManager->newShare();
$share->setNode($folder)                    // Node da pasta da conta cde
      ->setShareType(IShare::TYPE_GROUP)     // = 1
      ->setSharedWith('bimcde-12-membros')
      ->setPermissions(Constants::PERMISSION_READ)
      ->setSharedBy('cde')
      ->setShareOwner('cde');
$share->setTarget('/CDE/OBR1 – CDE');        // opcional; ver §3
$share = $shareManager->createShare($share);
```

Setters em `lib/public/Share/IShare.php`:
- `setNode` l.164
- `setShareType` l.215
- `setSharedWith` l.232
- `setPermissions` l.283
- `newAttributes`/`setAttributes` l.299/308
- `setSharedBy` l.418
- `setShareOwner` l.435
- `setTarget` l.562

Constantes:
- `IShare::TYPE_USER=0`, `TYPE_GROUP=1`, `TYPE_LINK=3`, `TYPE_EMAIL=4`, `TYPE_REMOTE=6`, `TYPE_CIRCLE=7`, `TYPE_REMOTE_GROUP=9`, `TYPE_ROOM=10`, `TYPE_DECK=12`, `TYPE_SCIENCEMESH=15` (`IShare.php` l.30–105);
- `OCP\Constants::PERMISSION_READ=1`, `UPDATE=2`, `CREATE=4`, `DELETE=8`, `SHARE=16`, `ALL=31` (`lib/public/Constants.php` l.23–49).

### Checagens que afetam o app
- `groupCreateChecks()` (Manager.php l.472): lança `AlreadySharedException` se o mesmo nó já estiver compartilhado com o mesmo grupo. A criação de obra deve tratar isso como **idempotente** (reutilizar o share existente).
- Exceções em `lib/public/Share/Exceptions/`: `AlreadySharedException`, `GenericShareException`, `ShareNotFound`, `IllegalIDChangeException`, `ShareTokenException`.
- **`shareapi_only_share_with_group_members`** (Manager.php l.1898, appconfig `core`): quando está ativo, o NC restringe com quem o *sharer* pode compartilhar.
  - **Resultado do teste da 1.3:** a criação **falha** ("Sharing is only allowed within your own groups"). No NC 35, `Manager::generalChecks` (l.~239–275) dispara `OCP\Interaction\RestrictInteractionEvent` para o dono e para o `sharedBy`. O `core/Listener/RestrictInteractionListener.php` recusa um `GroupReceiver` de que o usuário não é membro, ou que está em `shareapi_only_share_with_group_members_exclude_group_list`. O mesmo listener aplica `shareapi_exclude_groups` (compartilhamento desativado para o usuário) e `allowGroupSharing`.
  - **Solução (ADR-003):** a conta de serviço é membro de todos os grupos `bimcde-*`. Ela não recebe montagem, porque `MountProvider::filterShares` (l.338) ignora os shares de que o usuário é dono ou `sharedBy`. O setup check da 1.9 deve acusar se a conta cair num grupo de `shareapi_exclude_groups`.

## 2. Eventos (`lib/public/Share/Events/`)

| Evento | Disparo | Uso |
|---|---|---|
| `BeforeShareCreatedEvent` | Manager.php l.615 | **Veto**: `$event->setError($msg)` + `$event->stopPropagation()`. A l.617 lança `\Exception($error)`. Usar para a "obra sensível" (bloquear link/e-mail/federado em caminhos da obra, 1.9) e para impedir reshare não autorizado. |
| `ShareCreatedEvent` | l.654 | auditoria |
| `BeforeShareDeletedEvent` | l.1048 (filhos) e l.1198 | detectar a remoção manual de shares gerenciados (sem veto; registrar e reparar) |
| `ShareDeletedEvent` | — | auditoria |
| `ShareDeletedFromSelfEvent` | l.1219 | o membro "saiu" do share → repair avisa |
| `ShareMovedEvent` | l.1261 | o membro renomeou ou moveu a montagem (R-07) |
| `ShareTransferredEvent` | `files:transfer-ownership` | só **depois** do fato (ver `nc35-user-deletion.md`) |
| `ShareAcceptedEvent` | — | shares pendentes (aceite manual) |
| `VerifyMountPointEvent` | `apps/files_sharing/lib/ShareTargetValidator.php` l.62 | **posição da montagem**, ver §3 |

## 3. Onde a montagem aparece para o usuário (R-07)

1. Na criação, se o target for `null`, o Manager usa `<share_folder>/<nome do nó>` (Manager.php l.608–612). `share_folder` vem de `apps/files_sharing/lib/Helper.php::getShareFolder()` (l.54): config de sistema `share_folder`, que pode ser sobrescrita por usuário se `sharing.allow_custom_share_folder`.
2. Ao montar para cada destinatário, `ShareTargetValidator::verifyMountPoint()` (l.52–110):
   - separa `parent = dirname(target)` e `mountPoint = basename(target)`;
   - dispara **`VerifyMountPointEvent`** (pública, `@since 19`). Nela, `setParent(string)` (`@since 19`) e `setCreateParent(bool)` (`@since 34`) permitem mudar a pasta-pai e **criar a pasta-pai se não existir**;
   - se a pasta-pai não existir e `createParent` for falso, a montagem cai na `share_folder` padrão;
   - `generateUniqueTarget()` resolve colisões com sufixo " (2)";
   - se o resultado difere, grava o novo target do **destinatário** (`updateFileTarget`).
3. `moveShare(IShare, recipientId)` (l.1232–1262), para shares de grupo:
   - valida que o destinatário pertence ao grupo;
   - chama `$provider->move()`, que cria ou atualiza o sub-share por usuário com o target dele;
   - dispara `ShareMovedEvent`.

**Recomendação para a 1.3:**
- definir o target `'/CDE/<CÓDIGO> – <área>'` na criação;
- ouvir `VerifyMountPointEvent` e, para shares cujo `sharedBy` é a conta dona e cujo `sharedWith` começa com `bimcde-`, chamar `setParent('/CDE')` e `setCreateParent(true)`. Isso usa só API pública e dispensa `moveShare` por usuário na maioria dos casos;
- `moveShare` continua sendo o mecanismo do `bimcde:repair` para recolocar uma montagem.

**Não forçar:** se o usuário renomeou, o repair só avisa (decisão do plano).

**Achado da 1.3 (alvo ignorado ao entrar no grupo):** quando o usuário entra num grupo **depois** de o share existir, o `UserAddedToGroupListener` do files_sharing (aceite automático) chama `acceptShare` → `DefaultShareProvider::createUserSpecificGroupShare` (l.~510–535). Esse método grava o sub-share com `file_target = <share_folder>/<nome do nó>` e **ignora** o alvo do share de grupo. O listener de `VerifyMountPointEvent` não corrige isso, porque o alvo já vem errado.
- **Solução (ADR-003):** o `GroupSyncService`, depois de `addUser`, cria `/CDE` na home do membro (se faltar) e chama `moveShare($share, $uid)` para cada share do grupo. O `moveShare` usa o alvo do share de grupo e dispara `ShareMovedEvent`, que atualiza o cache de montagens.
- Com `sharing.enable_share_accept` (aceite manual), o `move` insere o sub-share já aceito (`DefaultShareProvider::move` l.628). Para o CDE isso é o desejado: o acesso é gerenciado.
- O `SharesUpdatedListener` (NC 35) também reage a `UserAddedEvent`/`ShareCreatedEvent` e revalida as montagens via `ShareRecipientUpdater` → `ShareTargetValidator::verifyMountPoint`.

## 4. Dono desativado: `hide_disabled_user_shares` ⚠️ (afeta 1.9 / teste 19 do spike)

Appconfig `files_sharing` → `hide_disabled_user_shares`. **Padrões inconsistentes no 35.0.3:**

| Local | Padrão lido |
|---|---|
| `lib/private/Share20/Manager.php` l.1573 (`isHiddenDisabledUserShare`, usado ao obter share por id/token, l.1606) | `'yes'` |
| `lib/private/Share20/Manager.php` l.1311 (`getSharesBy` com `onlyValid`) | `'no'` |
| `lib/private/Sharing/SharingBackend.php` l.635 (app `sharing` novo) | `'yes'` |

Com o valor efetivo `yes`, os shares cujo dono (ou `sharedBy`) está **desativado** são tratados como inexistentes. Portanto, **desativar a conta `cde` pode esconder todas as obras**. O teste 19 do spike (0.9) deve rodar com a chave ausente, `yes` e `no`, por WebDAV e pela UI, e registrar o resultado.

**Resultado do teste 19 (spike 0.9, WebDAV):** com `cde` desativada, `ele1` recebe 404 (PROPFIND e GET) com a chave **ausente** ou `yes`, e 207/200 com `no`. Logo, o padrão efetivo no caminho WebDAV é `yes`.

**Decisão proposta (ADR-001, achado 5):** a conta dona fica **ativada**, com o login bloqueado por outro meio (senha aleatória descartada + listener de login, 1.9). Fixar `no` também resolveria, mas é global e manteria visíveis os shares de qualquer usuário desativado.

## 5. O app novo `sharing` (NC 35)

- `apps/sharing/appinfo/info.xml`: versão 1.0.5, `min/max-version 35`. "Provides APIs and occ commands to manage shares". Comandos `sharing:create-share`, `sharing:get-shares`, `sharing:add-share-recipient` etc.
- Núcleo em `lib/private/Sharing/` (`SharingManager`, `SharingBackend`, `SharingRegistry`) e `core/Sharing/{Permission,Property,Recipient}`.
- **Não há namespace público `OCP\Sharing`** e **nenhum `IMountProvider`** nesse código (busca por `MountProvider` em `apps/sharing`, `lib/private/Sharing` e `core/Sharing` sem resultados). Ele não monta arquivos para destinatários. As pastas compartilhadas continuam montadas pelo `files_sharing` sobre o `Share20`.
- Ele registra listeners de `BeforeUserDeletedEvent` (`SharingManager.php` l.81; `core/Sharing/Recipient/UserShareRecipientType.php` l.44).
- **Decisão:** o app usa somente `OCP\Share\IManager`. Reavaliar no NC 36 (R-23).
