# NC 35 — Segurança da fase 1 (etapa 1.9): login da conta de serviço, tokens, setup check, obra sensível, eventos

- **Versão lida:** Nextcloud Server 35.0.3 (`/var/www/nextcloud`, `version.php` l.3)
- **Etapa:** 1.9 (pesquisa obrigatória N3) · **Usado em:** 1.9, 1.10, 5.11
- **Complementa:** `nc35-user-deletion.md` (exclusão de usuário, `AbortedEventException`), `nc35-sharing.md` (eventos de share), `nc35-notifications-activity.md` §5 (setup checks)
- Convenção: caminhos relativos a `/var/www/nextcloud`; "l." = linha no 35.0.3. Nenhum comando que altere a instância foi executado.

> **Correções em relação ao plano (`docs/PLANO.md`, etapa 1.9):**
> 1. **Uma exceção lançada num listener de `BeforeShareCreatedEvent` NÃO aborta o share:** `Share20\Manager::dispatchEvent()` captura e só registra em log (l.2092–2097). E o veto por `setError()` chega ao usuário como mensagem genérica. O mecanismo correto no NC 35 é **`OCP\Interaction\RestrictInteractionEvent`** + `InteractionRestrictedException` (§5).
> 2. **"Excluir a conta de serviço do *expire* de lixeira e versões" não existe no core:** a expiração é global (§4.4). O setup check deve verificar a política global, não uma exclusão por usuário.
> 3. **Não há API pública para listar os tokens de um usuário** (§2.3). Há API pública para **invalidar** todos eles.

---

## 1. Bloqueio de login da conta de serviço

### 1.1 Mapa de eventos e hooks (onde cada um é disparado)

| Evento / método | Onde dispara | Antes da senha? | Aborta com exceção? |
|---|---|---|---|
| `OCP\User\Events\BeforeUserLoggedInEvent` (`lib/public/User/Events/BeforeUserLoggedInEvent.php` l.18, `@since 18`) | O hook legado `\OC\User::preLogin` é convertido em `lib/private/Server.php` l.487–493: primeiro `OC_Hook 'pre_login'` (l.488), depois `dispatchTyped(new BeforeUserLoggedInEvent($uid, $password))` (l.492). Também `lib/private/legacy/OC_User.php` l.173 (backend Apache/SSO). | **Sim** | **Sim** (ver 1.2) |
| `BeforeUserLoggedInWithCookieEvent` (`…/BeforeUserLoggedInWithCookieEvent.php` l.19; `getUsername()` l.34) | `Session::loginWithCookie()` emite `preRememberedLogin` (`lib/private/User/Session.php` l.902) → `Server.php` l.502–506 | **Sim** (antes de validar o cookie) | Sim |
| `OCP\User\Events\PostLoginEvent` (`lib/public/User/Events/PostLoginEvent.php` l.18) | `Session::completeLogin()` l.361 | Não (senha já validada) | Sim, mas **o usuário já foi posto na sessão** (`setUser`, l.348) |
| `OCP\User\Events\UserLoggedInEvent` | `completeLogin()` emite `postLogin` (l.367) → `Server.php` l.494–501; também `OC_User.php` l.208 (Apache) | Não | Idem |
| `UserLoggedInWithCookieEvent` | `loginWithCookie()` l.989 → `Server.php` l.513 | Não | Idem |
| `Session::login()` (l.319) | `regenerateId`; se a "senha" for um token válido → `loginWithToken()`, senão `loginWithPassword()` | — | — |
| `Session::loginWithPassword()` (l.592) | `checkPasswordNoLogging()` → `completeLogin()`. **Não emite `preLogin`** (quem emite é o chamador). | — | — |
| `Session::loginWithToken()` (l.609) | **Emite `preLogin`** com o `loginName` do token (l.625) → `BeforeUserLoggedInEvent` | Sim | Sim |
| `Session::logClientIn()` (l.396) | **Emite `preLogin`** (l.404), depois testa token/senha | Sim | Sim |
| `Session::tryBasicAuthLogin()` (l.556) | chama `logClientIn()`; se falhar, lança `LoginException` (l.575/578) | — | — |
| `Session::completeLogin()` (l.334) | Usuário desativado → `DisabledUserException` (l.335–340); `PostLoginEvent` (l.361); `postLogin` (l.367); **se depois disso `isLoggedIn()` for falso** (l.373) → `throw new LoginException('Login canceled by app')` (l.378–379) | — | — |
| `OCP\Authentication\IApacheBackend` | `OC_User::loginWithApache()` (`OC_User.php` l.147): `setUserId($uid)` (l.154) **antes** do `BeforeUserLoggedInEvent` (l.173). Só se houver backend SSO (nenhum instalado aqui). | Não há senha | Sim, mas o uid já foi gravado na sessão |
| `OC\User\LoginException` (`lib/private/User/LoginException.php` l.13) | Classe **privada** (namespace `OC`). Tratada em `index.php` l.57–68 (401 + mensagem) e `ocs/v1.php` l.98 (401 "Unauthorised"). | — | — |

Cadeia do formulário web (`lib/private/Authentication/Login/Chain.php` l.29–44): `PreLoginHookCommand` (emite `preLogin`, `PreLoginHookCommand.php` l.24–31) → `UserDisabledCheckCommand` → `UidLoginCommand` (verifica a senha, l.28) → `LoggedInCheckCommand` → `CompleteLoginCommand` (`completeLogin`, l.22) → `CreateSessionTokenCommand` → … `TwoFactorCommand`.

### 1.2 A exceção do listener aborta de fato?

- `EventDispatcher::dispatchTyped()` (`lib/private/EventDispatcher/EventDispatcher.php` l.86) → `dispatch()` (l.72) **não tem `try/catch`**; `ServiceEventListener::__invoke` (l.35) só captura `QueryException` ao instanciar o listener (l.42).
- O emissor legado também não captura: `EmitterTrait::emit()` (`lib/private/Hooks/EmitterTrait.php` l.86–93). `User\Manager` é `PublicEmitter` (`lib/private/User/Manager.php` l.63).
- **Atenção:** quem captura é o `OC_Hook::emit` (`lib/private/legacy/OC_Hook.php` l.86–99), que engole tudo exceto `HintException`/`ServerNotAvailableException`. Isso afeta só o hook legado `pre_login` (`Server.php` l.488, cujo `'run' => true` **não** é por referência e é ignorado). O listener tipado roda **depois** dele e não é engolido.
- **Precedente real no core:** `apps/password_policy` registra `BeforeUserLoggedInEvent` e `BeforeUserLoggedInWithCookieEvent` (`apps/password_policy/lib/AppInfo/Application.php` l.48–49). O listener (`…/Listener/BeforeUserLoggedInEventListener.php` l.29–35) chama `ComplianceService::entryControl()`, que lança `OC\User\LoginException` (`ComplianceService.php` l.63–80) para barrar o login (senha expirada).
- **Normalização do nome:** `getUsername()` é o **nome de login**, não necessariamente o uid (docblock em `BeforeUserLoggedInEvent.php` l.35). O backend `Database` aceita **e-mail** como login (`lib/private/User/Database.php` `loadUser(..., $tryEmail = true)` l.382). O listener deve resolver: `IUserManager::get($login)` (`lib/public/IUserManager.php` l.73) **e** `getByEmail($login)` (l.222), e comparar os uids, ignorando maiúsculas e minúsculas. Também comparar com `ServiceAccount::uid()` e com a lista `protected_accounts`.

### 1.3 O que o usuário vê, por canal (exceção lançada no `BeforeUserLoggedInEvent`)

O resultado depende da **classe** da exceção:

| Canal | Caminho no código | `OC\User\LoginException` (privada) | Exceção do app que estende `OCP\HintException` | `\Exception` comum |
|---|---|---|---|---|
| Formulário web `POST /login` | `core/Controller/LoginController.php` `tryLogin` l.295 (sem catch, l.350) → `Dispatcher` repassa (`lib/private/AppFramework/Http/Dispatcher.php` l.120; nenhum middleware trata exceção genérica) → `index.php` | 401 + mensagem (`index.php` l.57–68) | página de erro **503** com o *hint* (`index.php` l.37–38), sem log | 500 genérico + log de erro (`index.php` l.86–92) |
| Basic auth em `index.php` / OCS (`/ocs/v2.php`) com senha **ou** app password | `OC::handleLogin()` (`lib/OC.php` l.1303–1327) → `tryBasicAuthLogin` → `logClientIn` (`preLogin` l.404); com app password também `login()` → `loginWithToken` (`preLogin` l.625). OCS: `ocs/v1.php` l.78 | OCS: **401 "Unauthorised"** (`ocs/v1.php` l.98–99); index: 401 | OCS: **500** "Internal Server Error" (`ocs/v1.php` l.100–111) | OCS 500 |
| WebDAV `remote.php/dav` (Basic, senha ou app password) — cliente desktop, apps móveis | `remote.php` **não** chama `handleLogin`; o Sabre chama `Auth::validateUserPass()` → `logClientIn()` (`apps/dav/lib/Connector/Sabre/Auth.php` l.77–104), que só trata `PasswordLoginForbiddenException` e `MaxDelayReached`. `Auth::check()` (l.113–124) converte **qualquer** `Exception` em `ServiceUnavailable` | **503** `"Classe: mensagem"` | **503** | **503** |
| WebDAV com `Authorization: Bearer` | `BearerAuth` → `tryTokenLogin` (`apps/dav/lib/Connector/Sabre/BearerAuth.php` l.74) → `loginWithToken` (`preLogin` l.625) | idem (503) | idem | idem |
| Cookie "lembrar-me" | `OC::handleLogin` l.1317–1321 → `loginWithCookie` → `BeforeUserLoggedInWithCookieEvent` | 401 | 503 | 500 |
| Login flow v2 (`/index.php/login/v2`) | O usuário faz login pelo formulário (linha 1) antes de `generateAppPassword` (`core/Controller/ClientFlowLoginV2Controller.php` l.239). `apptokenRedirect` (l.190) **não faz login**: só entrega um app password **já existente** (l.214–231), que depois cai na linha "Bearer/Basic com token" | bloqueado no login | — | — |
| `core/getapppassword` | Exige sessão autenticada (`core/Controller/AppPasswordController.php` l.64–110), obtida por Basic auth → `logClientIn` | bloqueado antes | — | — |
| `occ user:auth-tokens:add cde` | `core/Command/User/AuthTokens/Add.php` l.113: cria o token **sem login** (se não houver senha, só avisa, l.97–98) | **não bloqueável** na criação; o **uso** do token passa por `loginWithToken` → bloqueado | | |
| Sessão já existente | `getUser()` → `validateSession()` (`Session.php` l.177–227) só valida o token da sessão (`validateToken` l.772); **nenhum evento de login** | **não é derrubada** pelo listener | | |

Conclusões práticas:
- A exceção **aborta** em todos os canais, mas o **código HTTP varia** (401/500/503). Para o WebDAV é sempre 503, independentemente da classe. Isso é aceitável para uma conta sem clientes legítimos, mas pode disparar alertas de monitoração (documentar no guia do admin).
- Como o bloqueio acontece **antes** da verificação da senha, a resposta é a mesma com senha certa ou errada. Assim, **não há oráculo de senha** e o brute force contra `cde` não progride (o `handleLoginFailed`, l.472, nem é alcançado em `logClientIn`).
- `OC\User\LoginException` dá a melhor experiência (401), mas é **API privada**. Pelo AGENTS §0.4.5, usá-la exige **escalar**. A alternativa só com API pública é uma exceção do app que estende `OCP\HintException` (mensagem traduzida no navegador; 503/500 nas APIs).
- **Truque público para obter `LoginException` sem referenciá-la:** um listener de `UserLoggedInEvent` que chama `IUserSession::logout()` (`lib/public/IUserSession.php` l.40) faz o `completeLogin()` cair em `throw new LoginException('Login canceled by app')` (`Session.php` l.373–379), com 401 no navegador e na OCS. Isso só ocorre **depois** da senha validada (e o `lastLogin` já foi atualizado, l.354/358). Por isso serve como **segunda camada**, não como a primeira.

### 1.4 Recomendação (mecanismo mais robusto)

1. **Camada 1 (principal):** `ServiceAccountLoginGuard` registrado para `BeforeUserLoggedInEvent` **e** `BeforeUserLoggedInWithCookieEvent`. Se o login resolver para uma conta protegida, lança `ServiceAccountLoginBlockedException extends OCP\HintException` (mensagem traduzida) e registra auditoria. Cobre formulário web, Basic auth (senha e app password), Bearer, cookie, login flow v2 e `getapppassword`. Prioridade: `0` ou negativa (ex.: `-100`), para o `admin_audit` (que registra `BeforeUserLoggedInEvent` com prioridade 0, `apps/admin_audit/lib/AppInfo/Application.php` l.103) registrar a tentativa antes. Qualquer listener anterior que lance também bloqueia, o que não faz mal.
2. **Camada 2 (defesa em profundidade):** `UserLoggedInEvent` e `UserLoggedInWithCookieEvent` → se for a conta protegida, `IUserSession::logout()` + auditoria crítica. Cobre o caminho Apache/SSO (`OC_User.php` l.208) e qualquer emissor futuro que pule o `preLogin`.
3. **Camada 3 (higiene de credenciais):** `OCP\Authentication\Token\IProvider::invalidateTokensOfUser($uid, null)` (público, `lib/public/Authentication/Token/IProvider.php` l.29, `@since 24.0.8`; implementação `lib/private/Authentication/Token/Manager.php` l.255–262). Apaga **todos** os tokens: app passwords, tokens de sessão e tokens efêmeros. Com isso:
   - derruba sessões já abertas (sem token, `validateSession` → `logout()`, `Session.php` l.218–219);
   - faz o cookie "lembrar-me" falhar limpo (`loginWithCookie` não acha o token antigo, l.921–928 → `return false`).

   Rodar no comando de preparação da conta, num `TimedJob` (ex.: de hora em hora) e logo após ativar a proteção.

**O que NÃO cobre (riscos residuais):**
- **AppAPI (ExApps):** `OC::tryAppAPILogin` (`lib/OC.php` l.1352) → `AppAPIService::validateExAppRequestToNC` (`apps/app_api/lib/Service/AppAPIService.php` l.280) → `userSession->setUser($activeUser)` (l.346). Um ExApp age como **qualquer** usuário sem disparar eventos de login. Fica fora do alcance; o setup check pode avisar se `app_api` estiver ativo.
- Apps de personificação (ex.: *impersonate*, não instalado) e qualquer código que chame `IUserSession::setUser()` ou `setVolatileActiveUser()` (`Session.php` l.152/167).
- `occ` (roda sem login; o admin do servidor tem poder total, R-02), jobs em background e acesso direto a disco ou banco.
- Backend Apache/SSO: o uid entra na sessão (`OC_User.php` l.154) antes do evento. Por isso a camada 2 e a exigência de backend local (§3.3).
- Se o app for **desativado**, os listeners somem. Restam a senha aleatória descartada e os tokens invalidados. O setup check não roda com o app desativado (risco igual ao R-11; o guia de upgrade cobre).

---

## 2. App passwords e tokens da conta

### 2.1 Onde os tokens são criados (NC 35 só tem `PublicKeyTokenProvider`; não existe `DefaultTokenProvider`)

- Interface privada `OC\Authentication\Token\IProvider::generateToken` (`lib/private/Authentication/Token/IProvider.php` l.33). Implementação em `PublicKeyTokenProvider::generateToken` (`…/PublicKeyTokenProvider.php` l.61–106), por meio de `Token\Manager` (`…/Manager.php` l.54). **Nenhum evento antes ou durante a criação** (os únicos `dispatchTyped` do provider são `TokenInvalidatedEvent`, l.260/272).
- Chamadores (`grep generateToken(`):
  - sessão do navegador: `Session::createSessionToken` (`Session.php` l.665);
  - `core/getapppassword`: `AppPasswordController.php` l.94 e l.233;
  - login flow v1: `ClientFlowLoginController.php` l.282;
  - login flow v2: `core/Service/LoginFlowV2Service.php` l.156;
  - Configurações › Segurança: `apps/settings/lib/Controller/AuthSettingsController.php` l.120;
  - occ: `core/Command/User/AuthTokens/Add.php` l.113;
  - OAuth2: `apps/oauth2/lib/Controller/OauthApiController.php` l.356;
  - **webhooks:** `apps/webhook_listeners/lib/Service/TokenService.php` l.140 (token efêmero criado em nome de um usuário configurado num webhook, **sem login**);
  - reparo de migração: `lib/private/Repair/Owncloud/MigrateOauthTables.php` l.229.
- Eventos existentes:
  - `OC\Authentication\Events\AppPasswordCreatedEvent` (`lib/private/Authentication/Events/AppPasswordCreatedEvent.php` l.15) é **privado** e disparado **depois** da criação (`AppPasswordController.php` l.105/243, `ClientFlowLoginController.php` l.336, `Add.php` l.~123). Não é disparado por `AuthSettingsController` nem pelo `webhook_listeners`.
  - `OCP\Authentication\Events\TokenInvalidatedEvent` (`lib/public/Authentication/Events/TokenInvalidatedEvent.php` l.20, `@since 32`) é público, mas só na invalidação.
- **Conclusão:** **não dá para impedir a criação** de um token. Dá para torná-lo **inútil**: todo uso de token passa por `loginWithToken()` → `preLogin` → camada 1. E dá para **apagá-lo** com `invalidateTokensOfUser` (camada 3). Todos os caminhos de criação, exceto `occ` e `webhook_listeners`, exigem um login prévio da conta, que a camada 1 bloqueia.

### 2.2 2FA e tokens

- O 2FA **não se aplica a app passwords**: `logClientIn` só proíbe senha (não token) quando `isTwoFactorEnforced` ou `token_auth_enforced` (`Session.php` l.421–424 → `PasswordLoginForbiddenException`; no DAV vira `PasswordLoginForbidden`, `Auth.php` l.97–99).
- API pública: `OCP\Authentication\TwoFactorAuth\IRegistry::getProviderStates(IUser)` (`lib/public/Authentication/TwoFactorAuth/IRegistry.php` l.44). O critério do core está em `TwoFactorAuth\Manager::isTwoFactorAuthenticated` (`lib/private/Authentication/TwoFactorAuth/Manager.php` l.64–82: imposição por grupo **ou** algum provedor ativo, exceto `backup_codes`).
- Para uma conta **sem login interativo**, o 2FA é pouco relevante. Impor 2FA a `cde` bloquearia Basic auth com senha mesmo com o app desativado (bom). Por outro lado, no navegador abriria o *setup* de 2FA no login para quem tivesse a senha, que é descartada. **Sugestão:** no setup check, o 2FA é **informativo** (`info`), não `warning`. Fica registrado aqui como decisão a confirmar com o usuário, porque o plano pede "alerta se 2FA ausente".
- Tokens `wipe`: `WipeTokenException` (`lib/public/Authentication/Exceptions/WipeTokenException.php`) só ocorre quando alguém pede *remote wipe* de um token. Não interfere no bloqueio. Tokens `ONETIME_TOKEN` só valem em `/core/getapppassword-onetime` (`Session.php` l.454–458, l.882–887) e também passam pelo `preLogin`.

### 2.3 Detectar tokens (setup check)

- **Não há API pública de listagem.** O `IProvider` público só tem `invalidateTokensOfUser` (l.29) e `getToken` (l.40). `getTokenByUser($uid)` existe só na interface **privada** (`lib/private/Authentication/Token/IProvider.php` l.125; implementação `PublicKeyTokenProvider.php` l.327 → `PublicKeyTokenMapper::getTokenByUser` l.117–131, tabela `authtoken`).
- Opções, em ordem de preferência:
  1. **Não depender de listar:** invalidar periodicamente (camada 3) e, no setup check, usar sinais públicos (§3.3: `lastLogin` e impressão digital do hash).
  2. Ler `COUNT(*)` da tabela `authtoken` por `uid` via `IDBConnection`/QueryBuilder: só leitura, mas depende do **esquema do core**, que não é contrato. Exige ADR.
  3. `OC\Authentication\Token\IProvider::getTokenByUser`: API privada → **escalar** (AGENTS §0.4.5).
- O admin pode conferir manualmente com `occ user:auth-tokens:list cde` (`core/Command/User/AuthTokens/ListCommand.php`), o que vale citar no runbook.

---

## 3. Senha aleatória descartada

### 3.1 Como definir sem expor

- `IUser::setPassword($password, $recoveryPassword = null)` (implementação `lib/private/User/User.php` l.349–370). Num comando do app (ex.: `occ bimcde:service-account:harden`), gerar com `OCP\Security\ISecureRandom::generate(64, ISecureRandom::CHAR_ALPHANUMERIC . ISecureRandom::CHAR_SYMBOLS)` (`lib/public/Security/ISecureRandom.php` l.42/47/66), chamar `setPassword`, **não imprimir** e sobrescrever a variável.
  - Se o `password_policy` exigir regras próprias, gerar via `OCP\Security\Events\GenerateSecurePasswordEvent` (`lib/public/Security/Events/GenerateSecurePasswordEvent.php` l.30–56), que o `password_policy` atende.
  - `BeforePasswordUpdatedEvent` (l.350) é validado pelo `password_policy` (`apps/password_policy/lib/AppInfo/Application.php` l.46) e pode lançar exceção. O comando deve tratar isso.
- `occ user:resetpassword --password-from-env` (`core/Command/User/ResetPassword.php` l.47–50, l.71–74, `setPassword` l.126) também serve, mas a senha passa por variável de ambiente e pelo histórico do shell. **Preferir o comando do app.**

### 3.2 Efeitos colaterais de `setPassword`

- `BeforePasswordUpdatedEvent` (l.350), escrita no backend (l.357), `PasswordUpdatedEvent` (l.360) e o hook legado `post_setPassword` (`Server.php` l.483–486).
- Listeners de `PasswordUpdatedEvent`:
  - core `PasswordUpdatedListener` apaga o token de "esqueci a senha" (`core/Listener/PasswordUpdatedListener.php`; registro em `core/AppInfo/Application.php` l.106);
  - `settings\Hooks::onChangePassword` (`apps/settings/lib/Hooks.php` l.56–118) **só gera atividade e e-mail se `getLastLogin() !== 0`** (l.59–62) e **envia e-mail se a conta tiver e-mail** (l.101–117). Recomendação: a conta de serviço **sem e-mail** e **sem login** (`lastLogin = 0`), para não haver notificação;
  - `admin_audit` registra (l.88);
  - `files_external` guarda a senha para montagens com credencial de login (`apps/files_external/lib/AppInfo/Application.php` l.98);
  - `encryption` atualiza chaves, se ativo (`apps/encryption/lib/AppInfo/Application.php` l.103–104);
  - `password_policy` atualiza o histórico (l.47).
- **Não invalida tokens na hora.** Tokens que guardaram a senha antiga são marcados como inválidos na checagem a cada 5 min (`Session::checkTokenCredentials` l.705–760, `markPasswordInvalid` l.749). Tokens **sem senha** (ex.: `occ user:auth-tokens:add` sem senha, tokens de webhook) **continuam válidos**. Por isso, chamar `invalidateTokensOfUser` (§1.4) logo depois.

### 3.3 Como o setup check pode verificar "login habilitado com senha conhecida"

Não há como provar que ninguém sabe a senha. Sinais públicos propostos:

| Sinal | API | Alerta quando |
|---|---|---|
| Hash da senha mudou desde o endurecimento | `IUser::getPasswordHash()` (`lib/public/IUser.php` l.98, `@since 30`). No endurecimento, guardar `sha256(hash)` em appconfig `bimcde service_account_pw_fp` | a impressão digital difere: alguém redefiniu a senha, que agora é conhecida. Obs.: o backend refaz o hash só após um login com sucesso (`Database.php` l.365–368), o que também é um sinal |
| Login ocorreu | `IUser::getLastLogin()` (`IUser.php` l.59). É atualizado em todo login e em toda requisição de sessão válida (`Session.php` l.224, 354, 358, 982) | `> 0` ou maior que a linha de base gravada no endurecimento |
| Backend local | `IUser::getBackendClassName()` (`IUser.php` l.121; impl. `User.php` l.408–413; `Database::getBackendName()` = `'Database'`, `Database.php` l.530–531) | diferente de `'Database'` (LDAP/SAML) |
| Conta ativa | `IUser::isEnabled()` (`IUser.php` l.169) | `false`. Desativar esconde as obras (ADR-001, achado 5): **erro** |
| Proteção ligada | appconfig do app + existência da classe do listener | proteção desligada |
| Tokens | §2.3 | apenas se for aprovada a opção 2 ou 3 |

---

## 4. `ISetupCheck`

### 4.1 Registro e contrato
- `OCP\SetupCheck\ISetupCheck` (`lib/public/SetupCheck/ISetupCheck.php` l.17–35, `@since 28`): `getCategory()` l.24, `getName()` l.30, `run(): SetupResult` l.35.
- `SetupResult::success|info|warning|error(?string $description, ?string $linkToDoc, ?array $descriptionParameters)` (`lib/public/SetupCheck/SetupResult.php` l.74/87/100/113).
- Registro: `IRegistrationContext::registerSetupCheck(string $class)` (`lib/public/AppFramework/Bootstrap/IRegistrationContext.php` l.405).
- **Exemplo real e mínimo:** `apps/files_reminders/lib/SetupChecks/NeedNotificationsApp.php` l.17–41 (injeta `IAppManager` e `IL10N`; categoria `'system'`), registrado em `apps/files_reminders/lib/AppInfo/Application.php` l.49.
- Categorias usadas pelo core (`apps/settings/lib/SetupChecks/*`): `security`, `system`, `config`, `php`, `database`, `network`, `ai`. **Sugestão:** `security` para login e tokens; `system` para retenção e apps.
- Os setup checks também aparecem em `occ setupchecks` (`nc35-notifications-activity.md` §5), o que é útil nos testes.

### 4.2 Quota
- `IUser::getQuota(): string` (`IUser.php` l.273). Valor `'none'` = ilimitada. `'default'` herda de `files default_quota` (`User.php` l.558–571). Alertar se `!== 'none'`. Também há `getQuotaBytes()` (l.282, `@since 32`).

### 4.3 Apps habilitados
- `IAppManager::isEnabledForAnyone(string $appId): bool` (`lib/public/App/IAppManager.php` l.105; uso real em `NeedNotificationsApp.php` l.36) para `files_versions`, `files_trashbin`, `user_retention` e `app_api` (§1.4).

### 4.4 Retenção
- Sistema (config.php), via `IConfig::getSystemValue($key, $default)` (`lib/public/IConfig.php` l.51):
  - `trashbin_retention_obligation`, padrão `'auto'` (`apps/files_trashbin/lib/Expiration.php` l.36);
  - `versions_retention_obligation`, padrão `'auto'` (`apps/files_versions/lib/Expiration.php` l.37).
  - Para validar o formato (`D1, D2`/`auto`/`disabled`), reproduzir a lógica de `parseRetentionObligation` (trashbin l.124, versions l.135). As classes `Expiration` são internas dos apps.
- Jobs de expiração (appconfig, globais):
  - `files_trashbin background_job_expire_trash` (bool, padrão `true`, `apps/files_trashbin/lib/BackgroundJob/ExpireTrash.php` l.~28/49);
  - `files_versions background_job_expire_versions` (`'yes'`, `apps/files_versions/lib/BackgroundJob/ExpireVersions.php` l.36).
- Tamanho da lixeira: `IUserConfig` `files_trashbin trashbin_size` por usuário, com *fallback* no appconfig `files_trashbin trashbin_size` (`apps/files_trashbin/lib/Trashbin.php` l.430–443). Um valor baixo na conta de serviço faz a lixeira das obras expirar cedo. O setup check deve ler os dois.
- **Não existe exclusão por usuário da expiração** de lixeira ou versões no core: a política é global. O item do plano "não está excluída do *expire*" deve virar "política global de retenção ≥ mínimo do app (ex.: `30, auto`) e jobs de expiração não forçando `disabled`".

### 4.5 User retention (App Store)
- O app **não está instalado** nesta instância (não existe em `apps/` nem em `custom_apps/`, que só contém `bimcde`). **Não verificável localmente:** o nome da chave de configuração do grupo excluído não pôde ser lido. O setup check pode, com segurança, detectar o app (`isEnabledForAnyone('user_retention')`) e emitir `warning` pedindo ao admin que confirme manualmente a exclusão do grupo `bimcde-protegidos`. A leitura da chave fica pendente de pesquisa com o código do app.

---

## 5. Obra sensível (ISO-16): bloquear link, e-mail, federado

### 5.1 `BeforeShareCreatedEvent` **não** serve como veto com mensagem
- Existe (`lib/public/Share/Events/BeforeShareCreatedEvent.php`, `@since 28`; `setError()` l.40, `getError()` l.47) e é disparado em `Share20\Manager::createShare` l.614–618.
- `Manager::dispatchEvent()` (l.2092–2097) **captura `\Exception` e só registra em log**. Uma `GenericShareException` lançada no listener **é engolida** e o share é criado.
- O veto só funciona com `setError($msg)` + `stopPropagation()`. Nesse caso o Manager lança `\Exception($error)` (l.616–617), e o `ShareAPIController::createShare` a converte em `OCSForbiddenException('Failed to create share.')` (`apps/files_sharing/lib/Controller/ShareAPIController.php` l.819–821). **A mensagem traduzida não chega ao usuário.**

### 5.2 Mecanismo recomendado: `OCP\Interaction\RestrictInteractionEvent`
- `lib/public/Interaction/RestrictInteractionEvent.php` (`@since 34.0.2`, `#[Consumable]`). O docblock (l.20–27) diz que os listeners **devem** lançar `InteractionRestrictedException` (`lib/public/Interaction/InteractionRestrictedException.php` l.19, `extends HintException`, construtor `(message, hint)` em `lib/public/HintException.php` l.30).
- `isInteractionRestricted()` (l.68–98) captura a exceção, gera `CriticalActionPerformedEvent` (trilha de auditoria) e devolve o *hint* traduzido.
- No `Share20\Manager::generalChecks` (l.165–277), para **dono e iniciador** (l.257–263), cria `NodeResource($share->getNodeId(), $uid)` (l.266) e `ShareAction` com as permissões. O destinatário é mapeado por tipo (l.240–252):
  - `USER→UserReceiver`, `GROUP→GroupReceiver`, `LINK→LinkReceiver`, `EMAIL→EmailReceiver`, `REMOTE→RemoteUserReceiver`, `CIRCLE→CircleReceiver`, `REMOTE_GROUP→RemoteGroupReceiver`, `ROOM→RoomReceiver`, `DECK→DeckReceiver` (classes em `lib/public/Interaction/Receivers/`).
  - Se restrito, lança `GenericShareException($hint, code: 403)` (l.271/274). O `ShareAPIController` (l.816–818) devolve **`OCSForbiddenException($e->getMessage())`**: **a mensagem traduzida chega à UI.**
- **Exemplo real no core:** `core/Listener/RestrictInteractionListener.php` (l.47–82, ex.: `LinkReceiver|EmailReceiver` → `throw new InteractionRestrictedException('Public link sharing is not allowed.', $this->l10n->t(...))`, l.81–82), registrado em `core/AppInfo/Application.php` l.117. Também `apps/files_sharing` (l.136) e `apps/files` (l.109).
- O novo app `sharing` (`apps/sharing`, 1.0.5) usa o mesmo evento (`lib/private/Sharing/SharingManager.php` l.913–916), e o tipo de origem de arquivos devolve `NodeResource` (`apps/files/lib/Sharing/Source/NodeShareSourceType.php` l.94–95). **Os dois sistemas de share ficam cobertos por um único listener.**

### 5.3 Onde o evento roda (atenção)
- `createShare` (l.530), **`updateShare`** (l.708) e a promoção de *reshares* ao remover um share (l.1176). Consequências:
  - o listener precisa **permitir** os `GroupReceiver` dos grupos `bimcde-*` que o próprio app cria e atualiza (senão a criação e o encerramento de obra quebram);
  - shares de link criados **antes** de a obra virar sensível não podem mais ser editados, só excluídos. O comando que marca a obra como sensível deve **listar e remover ou avisar** os shares existentes de tipo LINK, EMAIL, REMOTE, REMOTE_GROUP e CIRCLE (`IManager::getSharesBy`, ver `nc35-sharing.md` §1).
- **Reshare:** como o evento é emitido também para o **iniciador** (`sharedBy`, l.260–262), o reshare por link de um membro com permissão SHARE é barrado.
- **`TYPE_SCIENCEMESH` (15):** no 35.0.3, `generalChecks` lança "Unknown share type" para tipos fora da lista (l.200–202), então não é criável por esse caminho. `ROOM` e `DECK` só existem com Talk e Deck (não instalados aqui), mas devem estar na lista de bloqueio. `CIRCLE` (Teams; `circles` instalado) pode conter membros externos ou por e-mail: **bloquear** na obra sensível.

### 5.4 O nó está dentro de uma obra?
- `NodeResource->nodeId` (l.31–36) é o **fileId**, igual em todas as montagens. `getNode()` (l.45–56) resolve na home do `userId` do evento.
- Como o evento é emitido também para o **dono** (a conta dona da obra), basta tratar o caso `event->userId === project->getOwnerUid()` (ou testar sempre por fileId). Para cada obra sensível do dono, `StructureBuilder::projectRoot($project)` (`lib/Service/StructureBuilder.php` l.126–135) + `$root->getFirstNodeById($nodeId) !== null`, o mesmo padrão de `FileContextService::relativePath` (`lib/Service/FileContextService.php` l.103–110). Também cobre o caso de o nó ser **a própria raiz da obra** ou um **ancestral** dela (compartilhar `/CDE` inteiro): verificar também se `projectRoot` está dentro do nó (comparar caminhos na home do dono).
- Manter em cache, por requisição, a lista de obras sensíveis (uma consulta), e não resolver se não houver nenhuma obra sensível.

### 5.5 Política proposta
Na obra sensível, lançar `InteractionRestrictedException` para `LinkReceiver`, `EmailReceiver`, `RemoteUserReceiver`, `RemoteGroupReceiver`, `CircleReceiver`, `RoomReceiver` e `DeckReceiver`. `UserReceiver`/`GroupReceiver` internos continuam governados pelas permissões dos shares (camada 1). Restringir também o reshare interno é uma opção de produto a decidir.

---

## 6. Eventos de nó e de grupo

### 6.1 Nós (`OCP\Files\Events\Node\*`)
- `HookConnector` (`lib/private/Files/Node/HookConnector.php`):
  - `BeforeNodeDeletedEvent` (l.111–116), `BeforeNodeRenamedEvent` (l.154–159) e `BeforeNodeCopiedEvent` (l.179–184): `catch (AbortedEventException)` → `$arguments['run'] = false`;
  - o `run` chega **por referência** a partir de `View` (`lib/private/Files/View.php` l.584–594, `runHooks` l.1338–1365), então a operação **não acontece**;
  - `NodeDeletedEvent` (l.126) e `NodeRenamedEvent` (l.169) vêm **depois** do fato e não são abortáveis.
- Exceção a usar: **`OCP\Exceptions\AbortedEventException`** (`lib/public/Exceptions/AbortedEventException.php` l.16, `@since 29`).
  - Qualquer **outra** exceção num listener desses eventos sobe pelo `OC_Hook::emit`, que **a engole e registra** (`OC_Hook.php` l.86–99): a operação **continua**. A única exceção a isso é `HintException`, que é relançada e vira erro genérico.
- Resposta WebDAV ao abortar: `File::delete` / `Directory::delete` → `unlink`/`rmdir` devolve `false` → `Sabre\DAV\Exception\Forbidden` **sem mensagem** (`apps/dav/lib/Connector/Sabre/File.php` l.549–551; `Directory.php` l.317–319): **HTTP 403**.
  - O cliente desktop tende a **baixar de novo** o item apagado localmente (nada se perde no servidor).
  - O teste #4 da 1.10 confirma o comportamento por versão do cliente.
- Com `files_trashbin`, a exclusão continua passando pelo hook `delete` da `View` (o wrapper move para a lixeira), então o veto vale. A **expiração** da lixeira e das versões opera fora desse caminho e não dispara estes eventos.
- O listener deve:
  - ignorar operações feitas pela própria conta de serviço ou pelo app (flag de "operação interna" no serviço, para não bloquear compensações e cópias da fase 5);
  - usar o `fileId` do nó de origem (o alvo de um rename é `NonExistingFile`);
  - em pastas estruturais, abortar só o que o modo ISO já não impede pelas permissões (no modo ISO só `cde` escreve; o risco real é o modo legado, com máscara).

### 6.2 Grupos
- `OC\Group\Group::delete()` (`lib/private/Group/Group.php` l.317–341):
  - `admin` nunca é excluído (l.319–321);
  - **`BeforeGroupDeletedEvent` (l.324) é disparado antes de qualquer alteração**, sem `try/catch`;
  - depois vêm o backend (l.328–333) e `GroupDeletedEvent` (l.335), só se teve sucesso.
- A remoção dos shares do grupo ocorre no **pós**: `Share20\GroupDeletedListener` (`lib/OC.php` l.1128; `lib/private/Share20/GroupDeletedListener.php` l.32 → `shareManager->groupDeleted`). No **pré** só há limpezas leves: `lib/private/Collaboration/Resources/Listener.php` l.45, `core/Sharing/Recipient/GroupShareRecipientType.php` l.45 e `apps/files_sharing` `SharesUpdatedListener` (l.128).
- **Conclusão: dá para ABORTAR a exclusão de grupos `bimcde-*`** com um listener de `BeforeGroupDeletedEvent` de **prioridade alta (ex.: 1000)** que lança exceção. É melhor que "recriar via repair", que perde os shares. Mensagens por canal:
  - OCS `DELETE /cloud/groups/{id}` (`apps/provisioning_api/lib/Controller/GroupsController.php` l.339–350): para a mensagem chegar à UI, lançar **`OCP\AppFramework\OCS\OCSForbiddenException`** (`lib/public/AppFramework/OCS/OCSForbiddenException.php` l.18), que o `OCSMiddleware::afterException` converte em resposta com a mensagem (`lib/private/AppFramework/Middleware/OCSMiddleware.php` l.44–51). Outra exceção vira 500;
  - `occ group:delete` (`core/Command/Group/Delete.php` l.51): a exceção sobe e o occ imprime a mensagem.

  Isso **muda o comportamento previsto no plano**: decisão de permissão → **escalar** (AGENTS §0.4.5). Se não for aprovado, manter `GroupDeletedEvent` → auditoria + repair.

### 6.3 Usuários (complemento a `nc35-user-deletion.md`)
- Ordem: `BeforeUserDeletedEvent` (`User.php` l.267) antes de tudo; `UserDeletedEvent` (l.334) depois.
- Prioridade: `registerEventListener($event, $listener, $priority = 0)` (`IRegistrationContext.php` l.123); maior roda antes.
- A trava da conta dona (1.10) usa `BeforeUserDeletedEvent` com prioridade 1000. **Encerrar a participação** de um membro excluído deve ficar no **`UserDeletedEvent`** (pós), porque a exclusão pode ser abortada por outro listener (inclusive o nosso).
- Mesma regra de mensagem: na OCS, `OCSForbiddenException`.

---

## 7. Recomendação de desenho (resumo)

1. `Listener/ServiceAccountLoginGuard` em `BeforeUserLoggedInEvent` + `BeforeUserLoggedInWithCookieEvent` (prioridade -100): resolve login/e-mail → uid; se protegido, auditoria + `ServiceAccountLoginBlockedException extends HintException`. **Escalar:** usar ou não `OC\User\LoginException` (401) no lugar.
2. `Listener/ServiceAccountPostLoginGuard` em `UserLoggedInEvent` + `UserLoggedInWithCookieEvent`: `IUserSession::logout()` + auditoria crítica.
3. `Service/ServiceAccountHardening` + `occ bimcde:service-account:harden`: senha `ISecureRandom` de 64 caracteres descartada, `invalidateTokensOfUser($uid, null)`, grava `pw_fp` e a linha de base do `lastLogin`, remove o e-mail da conta. Depois, `TimedJob` de hora em hora que reinvalida os tokens.
4. `SetupCheck/ServiceAccountCheck` (security): ativa, backend `Database`, quota `none`, `pw_fp` igual, sem login desde a linha de base, 2FA (info), `app_api` ativo (warning). `SetupCheck/RetentionCheck` (system): `files_versions`/`files_trashbin` ativos, retenção ≥ mínimo, jobs de expiração, `trashbin_size`, `user_retention` (warning manual).
5. `Listener/SensitiveProjectShareGuard` em `RestrictInteractionEvent`: bloqueia link, e-mail, federado, Teams, Talk e Deck em obra sensível por fileId, com cache por requisição. Ao marcar a obra como sensível, listar e remover os shares externos já existentes.
6. `Listener/StructuralNodeGuard` em `BeforeNodeDeletedEvent`/`BeforeNodeRenamedEvent`: `AbortedEventException` nas pastas estruturais, ignorando operações internas.
7. `BeforeGroupDeletedEvent` (prioridade 1000) para `bimcde-*`: abortar com `OCSForbiddenException`, **se aprovado**; senão, `GroupDeletedEvent` → auditoria + repair.

**Testes seguros na instância de dev (sem desativar nem excluir `cde`):**
- Basic auth como `cde` com senha **errada** em `remote.php/dav` (espera 503) e `ocs/v2.php/cloud/user` (espera 500 ou 401), e no formulário web. Como o bloqueio vem antes da senha, a resposta prova o bloqueio sem conhecer a senha. Comparar com um usuário comum com senha errada (401).
- `occ user:auth-tokens:add cde`, usar o token via `Bearer` e via Basic (espera bloqueio), depois `harden` e `occ user:auth-tokens:list cde` vazio.
- `occ setupchecks` antes e depois de `occ user:setting cde files quota 1 GB` (desfazer em seguida).
- Link público, e-mail e federado numa obra sensível de teste → OCS 403 com a mensagem traduzida; share de grupo `bimcde-*` continua funcionando.
- O teste "senha certa" usa um usuário descartável incluído em `protected_accounts`, nunca a senha real de `cde`. Resetar o brute force com `occ security:bruteforce:reset <ip>`.
- **Testes destrutivos só em instância descartável (`dev/reset.sh`):** exclusão de grupo, exclusão e rename de pastas estruturais via WebDAV e cliente de sync, sessão aberta derrubada pela invalidação.

**Riscos residuais:** AppAPI/`setUser` (§1.4); `occ` e acesso a disco ou banco; app desativado (listeners somem); códigos HTTP 5xx no DAV e na OCS para `cde`; tokens só detectáveis via API privada ou tabela (§2.3); User retention não verificado localmente.

---

## 8. Tabela-resumo

| Item | Evidência (arquivo:linha) | Conclusão |
|---|---|---|
| Login: evento pré-senha | `lib/private/Server.php:487-493`; `Authentication/Login/PreLoginHookCommand.php:24-31`; `User/Session.php:404, 625` | `BeforeUserLoggedInEvent` cobre formulário, Basic (senha e token), Bearer e login flow v2 |
| Login: exceção aborta | `EventDispatcher/EventDispatcher.php:72-88`; `Hooks/EmitterTrait.php:86-93`; `apps/password_policy/lib/ComplianceService.php:63-80` | Sim; o dispatcher não captura; há precedente no core |
| Login: resposta por canal | `index.php:37,57-68,86`; `ocs/v1.php:98-111`; `apps/dav/lib/Connector/Sabre/Auth.php:77-124` | Web 401/503/500, OCS 401/500, DAV sempre 503 |
| Cookie "lembrar-me" | `Session.php:902, 921-928`; `Server.php:502-506` | `BeforeUserLoggedInWithCookieEvent`; invalidar tokens faz falhar limpo |
| Sessão existente | `Session.php:177-227, 218-219` | Não é derrubada pelo listener; derrubar com `invalidateTokensOfUser` |
| 2ª camada pública | `Session.php:361-379`; `lib/public/IUserSession.php:40` | `logout()` em `UserLoggedInEvent` → "Login canceled by app" (401) |
| Bypass AppAPI | `lib/OC.php:1352`; `apps/app_api/lib/Service/AppAPIService.php:280, 346` | Não bloqueável; setup check avisa |
| Apache/SSO | `lib/private/legacy/OC_User.php:147-173, 208` | uid na sessão antes do evento; exigir backend local |
| Criação de tokens | `Token/PublicKeyTokenProvider.php:61-106, 260, 272`; `core/Command/User/AuthTokens/Add.php:113`; `apps/webhook_listeners/lib/Service/TokenService.php:140` | Sem evento de veto; o token fica inútil pelo `preLogin` |
| Invalidar tokens | `lib/public/Authentication/Token/IProvider.php:29`; `Token/Manager.php:255-262` | API pública; usar no harden e num job |
| Listar tokens | `lib/private/Authentication/Token/IProvider.php:125`; `PublicKeyTokenMapper.php:117-131` | Só privada ou tabela → escalar ou usar sinais indiretos |
| 2FA | `Session.php:421-424`; `TwoFactorAuth/IRegistry.php:44`; `TwoFactorAuth/Manager.php:64-82` | Não vale para tokens; no check, informativo |
| `setPassword` | `lib/private/User/User.php:349-370`; `apps/settings/lib/Hooks.php:59-62, 101-117`; `Session.php:705-760` | Eventos e e-mail se houver `lastLogin` e e-mail; tokens não são invalidados na hora |
| Sinais de "senha conhecida" | `lib/public/IUser.php:59, 98, 121, 169`; `User/Database.php:365-368, 530` | Impressão digital do hash, `lastLogin`, backend `Database`, ativa |
| Setup check | `lib/public/SetupCheck/ISetupCheck.php:24-35`; `SetupResult.php:74-113`; `IRegistrationContext.php:405`; `apps/files_reminders/lib/SetupChecks/NeedNotificationsApp.php:17-41` | Padrão confirmado; categorias `security`/`system` |
| Quota / apps | `IUser.php:273`; `User/User.php:558-571`; `App/IAppManager.php:105` | `getQuota() === 'none'`; `isEnabledForAnyone` |
| Retenção | `files_trashbin/lib/Expiration.php:36`; `files_versions/lib/Expiration.php:37`; `ExpireVersions.php:36`; `Trashbin.php:430-443` | Política global; não há exclusão por usuário |
| User retention | `custom_apps/` só contém `bimcde` | Não verificável localmente |
| `BeforeShareCreatedEvent` | `Share20/Manager.php:614-618, 2092-2097`; `ShareAPIController.php:819-821` | Exceção engolida; `setError` vira mensagem genérica |
| Veto de share com mensagem | `Interaction/RestrictInteractionEvent.php:20-27, 68-98`; `Share20/Manager.php:240-274`; `ShareAPIController.php:816-818`; `core/Listener/RestrictInteractionListener.php:81-82` | Usar `RestrictInteractionEvent` + `InteractionRestrictedException` |
| Escopo do veto | `Share20/Manager.php:530, 708, 1176`; `Sharing/SharingManager.php:913-916`; `apps/files/lib/Sharing/Source/NodeShareSourceType.php:94-95` | create/update/reshare e o app `sharing` novo; liberar os grupos `bimcde-*` |
| Nó na obra | `lib/Service/StructureBuilder.php:126-135`; `lib/Service/FileContextService.php:103-110`; `Interaction/Resources/NodeResource.php:31-56` | fileId → `projectRoot->getFirstNodeById` |
| Eventos de nó | `Files/Node/HookConnector.php:111-116, 154-159, 179-184`; `Files/View.php:584-594`; `legacy/OC_Hook.php:86-99`; `dav/.../File.php:549-551` | Abortar só com `AbortedEventException` → 403; outras exceções são engolidas |
| Grupos | `Group/Group.php:317-341`; `Share20/GroupDeletedListener.php:32`; `OCSMiddleware.php:44-51` | `BeforeGroupDeletedEvent` abortável (escalar a mudança de comportamento) |
| Usuários | `User/User.php:267, 334`; `IRegistrationContext.php:123` | Trava no pré (1.10); participação no pós |
