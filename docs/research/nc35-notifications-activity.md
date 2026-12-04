# NC 35 — Notificações, Activity, Dashboard, jobs e setup checks

- **Versão lida:** Nextcloud Server 35.0.3 (`/var/www/nextcloud/lib/public`)
- **Etapa:** 0.4 · **Usado em:** 1.9, 1.10, 4.x, 5.3, 5.11

Todas as interfaces abaixo são **públicas (OCP)**.

## 1. Notificações (sino)

| Item | Onde |
|---|---|
| `OCP\Notification\INotifier` | `lib/public/Notification/INotifier.php`: `getID(): string` (l.27), `getName(): string` (l.35), `prepare(INotification $n, string $languageCode): INotification` (l.51) |
| Notificação não é deste app | lançar `OCP\Notification\UnknownNotificationException` (`…/UnknownNotificationException.php`). Não usar `\InvalidArgumentException` puro (legado). |
| Registro | `IRegistrationContext::registerNotifierService(string $class)` (l.281) |
| Emissão | `OCP\Notification\IManager::createNotification()` → `setApp('bimcde')->setUser($uid)->setDateTime()->setObject($type, $id)->setSubject($key, $params)` → `notify()`. Remover com `markProcessed()`. |
| Tradução | dentro de `prepare`, `IFactory::get('bimcde', $languageCode)`. Usar `setRichSubject`/`setParsedSubject` com rich objects (`user`, `file`, `highlight`). |

**Regra do app:** subject e params guardam **chaves e IDs neutros**. O texto e a letra de estado (C/S…) são gerados em `prepare` no idioma do destinatário, coerente com o banco neutro (5.1).

## 2. Activity

| Item | Onde |
|---|---|
| `OCP\Activity\IProvider::parse($language, IEvent $event, ?IEvent $previousEvent = null)` | `lib/public/Activity/IProvider.php` l.31. Lança `OCP\Activity\Exceptions\UnknownActivityException` quando o evento não é do app |
| `OCP\Activity\ActivitySettings` (classe abstrata) | `lib/public/Activity/ActivitySettings.php`: `getIdentifier`, `getName`, `getGroupIdentifier`, `getGroupName`, `getPriority`, `canChangeStream`, `isDefaultEnabledStream`, `canChangeMail`, `isDefaultEnabledMail`, `canChangeNotification`, `isDefaultEnabledNotification` |
| `OCP\Activity\IFilter` | filtro na barra lateral do app Activity |
| Emissão | `OCP\Activity\IManager::generateEvent()` → `setApp/setType/setAffectedUser/setAuthor/setObject/setSubject` → `publish()` |
| Registro | provider, settings e filter vão no `info.xml`, em `<activity><providers>/<settings>/<filters>` (padrão do app activity) |

**R-15:** as cópias feitas pela conta `cde` aparecem no Activity nativo do Files com o autor `cde`. O provider próprio usa `setAuthor($atorReal)` nos eventos do workflow.

## 3. Dashboard

- `OCP\Dashboard\IAPIWidgetV2 extends IWidget`: `getItemsV2(string $userId, ?string $since = null, int $limit = 7): WidgetItems` (`lib/public/Dashboard/IAPIWidgetV2.php` l.24).
- Registro: `IRegistrationContext::registerDashboardWidget(string $class)` (l.65).

## 4. Background jobs

- `OCP\BackgroundJob\TimedJob` (`lib/public/BackgroundJob/TimedJob.php` l.22):
  - `setInterval(int $seconds)` l.33;
  - `setTimeSensitivity(int)` l.67: `TIME_INSENSITIVE` para a integridade diária (roda na janela de manutenção configurada; a instância de dev usa `maintenance_window_start=1`).
- `OCP\BackgroundJob\QueuedJob`: execução única (cópias grandes da 5.3).
- `Job::setAllowParallelRuns(bool)` (`Job.php` l.118): usar **`false`** nos jobs do workflow, para evitar duas cópias concorrentes. O método abstrato é `run($argument)` (l.133).
- Enfileirar: `OCP\BackgroundJob\IJobList::add(string $class, mixed $argument)`.
- Os jobs recorrentes são declarados em `info.xml` (`<background-jobs>`).

## 5. Setup checks (Administração › Visão geral)

- `OCP\SetupCheck\ISetupCheck` (`lib/public/SetupCheck/ISetupCheck.php`, `@since 28.0.0`): `getCategory(): string`, `getName(): string`, `run(): SetupResult`.
- `SetupResult::success|info|warning|error($description, $linkToDoc)`.
- Registro: `IRegistrationContext::registerSetupCheck(string $class)` (l.405).
- Também aparecem em `occ setupchecks`, útil para os testes de integração da 1.9/1.10.

## 6. Eventos de listener (registro)

`IRegistrationContext::registerEventListener(string $event, string $listener, int $priority = 0)` (l.123). Prioridade maior roda antes (ver `nc35-user-deletion.md`).
