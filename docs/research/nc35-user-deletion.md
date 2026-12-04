# NC 35 — Exclusão de usuário e bloqueio de operações (conta dona, R-01)

- **Versão lida:** Nextcloud Server 35.0.3 (`/var/www/nextcloud`)
- **Etapa:** 0.4 · **Usado em:** 1.9, 1.10, 5.11

## 1. Caminho único: `OC\User\User::delete()`

`lib/private/User/User.php` l.257:

1. Se não houver backend, retorna `false`.
2. Emite o hook legado `\OC\User::preDelete` (l.265). Em `lib/private/Server.php` l.470 ele vira `OC_Hook 'OC_User' 'pre_deleteUser'`. **Nenhum listener no core ou nos apps empacotados** (busca por `pre_deleteUser` e `'preDelete'`); apps de terceiros podem existir.
3. **`dispatchTyped(new BeforeUserDeletedEvent($this))`** (l.267). É o primeiro efeito relevante. **Nada foi alterado ainda.**
4. Só depois marca `core.deleted=true` (l.271), apaga no backend etc., e dispara `UserDeletedEvent` (l.334).

Quem chama `delete()`:

| Canal | Arquivo | Tratamento de erro |
|---|---|---|
| UI (Configurações › Contas) | usa a OCS do `provisioning_api` | — |
| OCS `DELETE /cloud/users/{id}` | `apps/provisioning_api/lib/Controller/UsersController.php` l.1633 | `false` → `OCSException(101)`; outra exceção sobe |
| `occ user:delete` | `core/Command/User/Delete.php` l.46 | `false` → mensagem e código 1; exceção sobe |

## 2. O dispatcher não engole exceções

- `lib/private/EventDispatcher/EventDispatcher.php`: `dispatchTyped()` (l.86) não tem `try/catch`.
- `addListener`/`addServiceListener` aceitam `int $priority` (l.38/51; Symfony: **maior roda antes**).
- `IRegistrationContext::registerEventListener(string $event, string $listener, int $priority = 0)` (l.123).

**Listeners do core e dos apps de `BeforeUserDeletedEvent`** (todos com prioridade padrão 0):

| Listener | Efeito |
|---|---|
| `apps/files_trashbin/lib/Listener/EventListener.php` l.64 | **`Trashbin::deleteUser()` — apaga a lixeira inteira** |
| `core/AppInfo/Application.php` l.103 → `UserDeletedFilesCleanupListener` | prepara a remoção da home |
| `apps/dav/lib/Listener/UserEventsListener.php` l.69 → `preDeleteUser` | só coleta calendários e contatos para apagar depois |
| `lib/private/Sharing/SharingManager.php` l.81 e `core/Sharing/Recipient/UserShareRecipientType.php` l.44 | limpeza do app `sharing` novo |

**Conclusão:** um listener do app registrado com **prioridade alta** (ex.: `1000`) roda **antes** da lixeira. Se ele lançar uma exceção, a exclusão é abortada sem efeitos.

Limite: um app de terceiros que use o hook legado `preDelete` roda antes de nós. O setup check pode listar os apps ativos que conectam esse hook? Não há API para isso; documentar no guia.

A **mensagem exibida** depende do canal: a OCS converte a exceção não tratada em erro 500 genérico. O teste da 1.10 verifica o que a UI mostra. Se for genérico, avaliar:
- lançar `OCP\AppFramework\OCS\OCSForbiddenException` (a OCS mostra a mensagem);
- em contexto CLI, uma exceção comum basta (o occ imprime a mensagem).

## 3. Rotas sem evento bloqueante

- `occ files:transfer-ownership`: só `ShareTransferredEvent`, depois do fato. Os arquivos são **movidos**, não apagados. Detectar via integridade (5.11).
- Exclusão automática por apps (ex.: *User retention*, da loja): também passa por `User::delete()`, então **é bloqueada** pela trava. O setup check continua avisando, para evitar ruído e notificações diárias.
- Acesso direto a disco ou banco: fora do alcance (R-02).

## 4. Abortar operações de arquivo: `AbortedEventException`

- `OCP\Exceptions\AbortedEventException` (`lib/public/Exceptions/AbortedEventException.php`, `@since 29.0.0`).
- `lib/private/Files/Node/HookConnector.php`:
  - `BeforeNodeDeletedEvent` (l.111–117);
  - `BeforeNodeRenamedEvent` (l.154–160);
  - `BeforeNodeCopiedEvent` (l.179–185).
  
  Para os três, o connector faz `catch (AbortedEventException)` → `$arguments['run'] = false` + log de warning. A operação do `View` **não acontece**.
- Não há catch para `BeforeNodeCreatedEvent`/`BeforeNodeWrittenEvent` nesse trecho: uma exceção ali sobe para o chamador. Não usar para bloquear escrita; para isso existe a máscara ou as permissões de share.

**Para a 1.10 (opção "impedir exclusão em massa no WIP"):** um listener de `BeforeNodeDeletedEvent` que lança `AbortedEventException` é viável pela API pública. Pendente de teste:
1. qual código HTTP o WebDAV devolve quando `run=false` (esperado: falha genérica, 403 ou 500?);
2. como o cliente desktop reage: ele pode tentar baixar de novo o que o usuário apagou localmente. Isso é aceitável, porque nada se perde.

O teste #4 da 1.10 registra os dois.

## 5. Lixeira da obra (`ITrashManager`)

- `OCA\Files_Trashbin\Trash\ITrashManager` (`apps/files_trashbin/lib/Trash/ITrashManager.php`): **interno do app files_trashbin**, não OCP. Estende `ITrashBackend` (`…/Trash/ITrashBackend.php`): `listTrashRoot(IUser)` l.27, `listTrashFolder(ITrashItem)` l.36, `restoreItem(ITrashItem)` l.44, `removeItem(ITrashItem)` l.52, `getTrashNodeById(IUser, int)` l.69. O próprio `ITrashManager` acrescenta `getTrashRootItem()` l.41 e `pauseTrash()`/`resumeTrash()` l.48/53.
- Por ser interno, usar com `class_exists` e degradar com elegância (a tela some se o app estiver desativado). Registrar como dependência privada no ADR da 1.10.
- Alternativa pública: WebDAV `trashbin/<uid>/trash` como a conta dona. Exige credencial (app password) da conta dona, o que é pior para a segurança. **Preferir `ITrashManager`.**
