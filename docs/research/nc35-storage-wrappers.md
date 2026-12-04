# NC 35 — Storage wrappers (base para a máscara, camada 2)

- **Versão lida:** Nextcloud Server 35.0.3 (tarball oficial, `/var/www/nextcloud`)
- **Etapa:** 0.4 · **Usado em:** 0.9 (spike), 1.6 (máscara definitiva)
- Caminhos relativos à raiz do servidor. As linhas são aproximadas e podem mudar em patches.

## 1. Registro: evento público `BeforeFileSystemSetupEvent`

| Item | Onde |
|---|---|
| Classe do evento | `lib/public/Files/Events/BeforeFileSystemSetupEvent.php` (OCP) |
| Método | `addStorageWrapper(string $name, callable $wrapper, int $priority = 50): void` (l.50), `@since 35.0.0` |
| Tipagem do callable (PHPDoc) | `callable(string $mountPoint, IStorage $storage): IStorage` |
| Prioridade | `int<0, 100>` |
| Disparo | `lib/private/Files/SetupManager.php` l.320 (`dispatchTyped`). Logo depois (l.324–329) cada wrapper é repassado a `StorageFactory::addStorageWrapper($name, $callable, $priority, $mounts)` |
| Hook legado | Na l.318 ainda roda `OC_Hook::emit('OC_Filesystem', 'preSetup', …)` (marcado `// TODO remove hook`). **Não usar.** |

**Como registrar** (no `Application::register()`):

```php
$context->registerEventListener(BeforeFileSystemSetupEvent::class, FileSystemSetupListener::class);
// no listener:
$event->addStorageWrapper(PermissionMaskWrapper::class, fn (string $mp, IStorage $s): IStorage => …, 0);
```

### Terceiro argumento (`IMountPoint`)
O `StorageFactory` chama todos os wrappers com **três** argumentos: `$mountPoint`, `$storage` e `IMountPoint $mount`. Ver `lib/private/Files/Storage/StorageFactory.php` l.69 e os wrappers internos em `SetupManager.php` l.171–240.

O contrato público do evento documenta só **dois**. Por isso o app **não deve depender do 3º argumento**. Para saber se o storage é de um compartilhamento, usar `$storage->instanceOfStorage(\OCP\Files\Storage\ISharedStorage::class)`, uma interface pública. Pelo storage também se chega a `getShare(): IShare`.

## 2. Ordem de aplicação (prioridade)

`lib/private/Files/Storage/StorageFactory.php`:
- `addStorageWrapper()` (l.25): se o nome já está registrado, retorna `false`, porque o nome é a chave. Também aplica o wrapper às montagens já existentes.
- `wrap()` (l.61–75): faz `uasort` por prioridade **decrescente** (`$b['priority'] - $a['priority']`) e aplica os wrappers em sequência. Cada um envolve o resultado do anterior.

**Consequência:** a maior prioridade é aplicada primeiro e fica **mais interna** (perto do storage real). A menor prioridade fica **mais externa** e recebe a chamada primeiro.

| Wrapper | Prioridade | Fonte |
|---|---|---|
| `mount_options`, `sharing_mask`, `Availability`, `Encoding`, `Quota`, `readonly` (core) | 50 | `SetupManager.php` l.171–240 |
| `files_lock` `LockWrapper` | 10 | `apps/files_lock/lib/Listeners/BeforeFileSystemSetupListener.php` l.42–51 |
| `files_trashbin` `Storage` | **1** | `apps/files_trashbin/lib/Listener/EventListener.php` l.69–82 |

**Recomendação para o spike 0.9: prioridade `0`.** Assim a máscara fica do lado de fora da lixeira e do lock, e nega `unlink`/`rename` **antes** que o wrapper da lixeira mova o arquivo para o trash. É o que o teste #4 da matriz exige: um DELETE negado não pode aparecer na lixeira de ninguém. O spike deve confirmar isso empiricamente com uma chamada de log na ordem real.

Se houver empate de prioridade, `uasort` é estável no PHP 8, então vale a ordem de registro. Não depender disso.

## 3. Classe base e modelos no core (API privada)

| Classe | Arquivo | Observação |
|---|---|---|
| `OC\Files\Storage\Wrapper\Wrapper` | `lib/private/Files/Storage/Wrapper/Wrapper.php` (l.29) | **Privada.** Base de todos os wrappers. Implementa `Storage`, `ILockingStorage` e `IWriteStreamStorage`. |
| `OC\Files\Storage\Wrapper\PermissionsMask` | `…/Wrapper/PermissionsMask.php` | Máscara de permissões para o storage inteiro. Sobrescreve `isUpdatable/isCreatable/isDeletable/isSharable/getPermissions/rename/copy/touch/mkdir/rmdir/unlink/file_put_contents/fopen/getCache/getMetaData/getDirectoryContent`. |
| `OC\Files\Storage\Wrapper\DirPermissionsMask` | `…/Wrapper/DirPermissionsMask.php` | **Novo no NC 35** (copyright 2026). Estende `PermissionsMask` e aplica a máscara **só a um subdiretório** (`checkPath`). Usado em `apps/dav/appinfo/v1/publicwebdav.php` e `v2/publicremote.php`. É o **modelo mais próximo** do que a camada 2 precisa: máscara por prefixo de caminho. |
| `OC\Files\Cache\Wrapper\CachePermissionsMask` | `lib/private/Files/Cache/Wrapper/CachePermissionsMask.php` (`formatCacheEntry` l.24) | Aplica a máscara nas entradas de cache (o que o PROPFIND e a UI leem). |
| `OC\Files\Cache\Wrapper\CacheDirPermissionsMask` | `…/Cache/Wrapper/CacheDirPermissionsMask.php` | Versão por subdiretório. |
| `OCP\Files\Storage\ISharedStorage` | `lib/public/Files/Storage/ISharedStorage.php` | Pública: `getShare(): IShare`. |
| `OCA\Files_Sharing\SharedStorage` | `apps/files_sharing/lib/SharedStorage.php` | Estende `Jail`. Interna do app files_sharing. |

### ⚠️ Armadilha confirmada: métodos repassados direto
Em `Wrapper.php`, estes métodos vão **direto ao storage interno**, sem passar pelas checagens de permissão do próprio wrapper:

- `copyFromStorage()` (l.337) — só chama `$this->copy()` se a origem for o próprio wrapper;
- `moveFromStorage()` (l.346) — idem, com `rename()`;
- `writeStream()` (l.389) — usado pelo upload em chunks e pelo `View::fromTmpFile`.

Nem o `PermissionsMask` do core sobrescreve esses três. A máscara do app **precisa sobrescrever** os três e checar o **destino**: CREATE no diretório-pai ou UPDATE no arquivo. Senão:
- um MOVE vindo de outro storage (ex.: da home do usuário para dentro do share) passa;
- um upload em chunks (`.file` → destino) passa.

Isso corresponde aos testes #5, #6 e #9 da matriz.

## 4. Negação

- Lançar `OCP\Files\ForbiddenException($message, $retry = false)` (pública). O Sabre/DAV converte para **403**.
- Mensagem traduzida via `IL10N` do app.
- Os métodos booleanos (`isCreatable` etc.) só retornam `false`. O PROPFIND reflete a máscara via `getCache()`/`getMetaData()`/`getPermissions()`, por isso os três precisam ser mascarados de forma **coerente**.

## 5. Riscos e decisões que vão para o ADR-001

1. Dependência de API **privada** (`OC\…`): `Wrapper`, `PermissionsMask` e `CacheWrapper`. Fica isolada em `lib/Storage/`, com o Psalm configurado para acusar `OC\` fora dessa pasta (LESSONS §L-6).
2. **Fail-open:** com o app desabilitado, o evento não registra o wrapper e as permissões voltam às do share (R-11).
3. **Cache distribuído:** o filecache guarda as permissões **sem máscara**, e a máscara é aplicada na leitura. Não gravar permissões mascaradas no cache, senão contamina o dono.
4. O `DirPermissionsMask` do core foi pensado para **um** caminho. A camada 2 precisa de várias regras por usuário (via `PathRuleResolver`). Copiar o padrão, não a classe.
