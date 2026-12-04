# NC 35 — Frontend: integração com o Files, bibliotecas e CSP

- **Versões lidas:** Nextcloud Server 35.0.3 (`/var/www/nextcloud/package.json`, `apps/files`) e `@nextcloud/files` **4.1.1** (pacote npm, `dist/**/*.d.ts`)
- **Etapa:** 0.4 · **Usado em:** 0.5, 1.8, 2.1, 2.5, 5.4

## 1. Versões das bibliotecas usadas pelo próprio servidor (fixar no `package.json` do app)

Do `package.json` do servidor 35.0.3:

| Pacote | Faixa |
|---|---|
| `vue` | ^3.5.44 |
| `@nextcloud/vue` | ^9.14.1 |
| `@nextcloud/files` | ^4.1.1 |
| `@nextcloud/l10n` | ^3.4.1 |
| `@nextcloud/axios` | ^2.5.2 |
| `@nextcloud/router` | ^3.1.0 |
| `@nextcloud/initial-state` | ^3.0.0 |
| `@nextcloud/dialogs` | ^8.0.0 |
| `@nextcloud/sharing` | ^1.0.0-beta.4 (não usado pelo app) |

Na 0.5, usar estas faixas. Divergir só com ADR.

## 2. Como o app entra no Files

Eventos PHP (`apps/files/lib/Event/`, internos do app Files, mas são o mecanismo documentado para apps):
- `OCA\Files\Event\LoadAdditionalScriptsEvent`: carregar o script de integração (ações e aba) com `Util::addScript('bimcde', 'bimcde-files')`. Exemplos: `apps/files_versions`, `apps/files_sharing`.
- `OCA\Files\Event\LoadSidebar`: scripts da barra lateral. Ex.: `apps/files_versions/lib/Listener/LoadSidebarListener.php`.

Os dois são registrados com `registerEventListener` no `Application::register()`.

## 3. API JS `@nextcloud/files` 4.1.1

| Função | Arquivo `.d.ts` | Notas |
|---|---|---|
| `registerFileAction(action: IFileAction)` | `dist/ui/actions/fileAction.d.ts` l.105 | Campos de `IFileAction` (l.34+): `id`, `displayName(ctx)`, `title?(ctx)`, `iconSvgInline(ctx)`, `enabled?(ctx)`, `exec(ctxSingle) → Promise<boolean\|null>`, `execBatch?`, `order?`, `hotkey?`, `destructive?`, `parent?`, `default?`, `inline?`, `renderInline?`. **Atenção:** `displayName` e `iconSvgInline` recebem o contexto como função (mudou na v4). |
| `registerSidebarTab(tab: ISidebarTab)` | `dist/ui/sidebar/SidebarTab.d.ts` l.96 | Ver §3.1 |
| `registerSidebarAction` | `dist/ui/sidebar/SidebarAction.d.ts` l.47 | Ações no cabeçalho da sidebar |
| `registerFileListAction` | `dist/ui/actions/fileListAction.d.ts` l.29 | Ações da pasta atual |
| `registerFileListHeader` | `dist/ui/headers/listHeaders.d.ts` l.20 | Faixa acima da lista; pode mostrar o banner "Área Compartilhado – somente leitura" |
| `registerFileListFilter` | `dist/ui/filters/functions.d.ts` l.10 | Filtros (ex.: por estado) |
| `registerDavProperty(prop, ns?)` | `dist/dav/davProperties.d.ts` l.23 | Pedir uma propriedade DAV extra no PROPFIND do Files. Útil na 5.4, se o app expuser uma propriedade `bimcde:state` via plugin Sabre (decidir lá). |
| `getNavigation()`, `View`, `Column` | `dist/ui/navigation/*.d.ts` | `IColumn` = `{id, title, render(node, view): HTMLElement, sort?, summary?}`. Colunas são definidas **por View** (`IView.columns?`, `view.d.ts` l.66). |

### 3.1 Aba de sidebar = Web Component
`ISidebarTab` (`SidebarTab.d.ts` l.43–96):
- `id`, `displayName` (string), `iconSvgInline`, `order`;
- **`tagName`**: nome de um **Custom Element**. Deve começar com o appid; nome sugerido `bimcde-files-sidebar-tab`;
- `enabled?(ctx)`, `onInit?(): Promise<void>` (lugar preferido para `customElements.define()`).

O componente recebe as propriedades `node`, `folder?`, `view?` e `active`.

**Implementação na 1.8:** usar `defineCustomElement` do Vue 3 (`vue` ≥ 3.5) envolvendo o componente da aba. O CSS precisa ir para dentro do shadow DOM: o modo `customElement` do Vite/Vue injeta os estilos do SFC. Os componentes `@nextcloud/vue` dentro de shadow DOM podem perder estilos globais. Testar na 1.8; se necessário, usar `shadowRoot: false` (opção do `defineCustomElement` no Vue ≥ 3.5) e escopar o CSS manualmente.

### 3.2 Consequência para a 5.4 (coluna de estado)
Não existe API para acrescentar coluna às views **do Files** ("Todos os arquivos"). Uma coluna só existe numa **View própria** do app, registrada com `getNavigation().register(new View({... columns: [...]}))`.

**Decisão sugerida para a 5.4:** criar a View "CDE" no Files, que lista as obras com as colunas Estado/Revisão. Nas views nativas, o estado aparece pela **tag de sistema** (já prevista) e pela aba da sidebar.

## 4. CSP para o visualizador (WASM + workers)

`lib/public/AppFramework/Http/EmptyContentSecurityPolicy.php`:
- `allowEvalWasm(bool $state = true)` l.103, `@since 28.0.0` → `'wasm-unsafe-eval'` no script-src;
- `addAllowedWorkerSrcDomain(string $domain)` l.338, `@since 15.0.0` → usar `'blob:'` e `'self'`;
- `addAllowedScriptDomain`, `addAllowedConnectDomain` (l.115/221) se necessário.

Dois mecanismos:
1. **Preferido: por resposta.** No `PageController::viewer()`, criar `new ContentSecurityPolicy()`, aplicar `->allowEvalWasm()->addAllowedWorkerSrcDomain('blob:')->addAllowedWorkerSrcDomain("'self'")` e chamar `$response->setContentSecurityPolicy($csp)`. O escopo é só a página do visualizador e não exige checar a rota.
2. Global: `OCP\Security\CSP\AddContentSecurityPolicyEvent::addPolicy(EmptyContentSecurityPolicy)` (`lib/public/Security/CSP/AddContentSecurityPolicyEvent.php` l.44, disparado em `lib/private/Security/CSP/ContentSecurityPolicyManager.php` l.39). Afeta **todas** as páginas. Só usar se o viewer precisar rodar dentro de outra página (não previsto, D6).

O plano (2.1) citava o evento: **trocar pelo mecanismo 1** (atualizado no PLANO).

pdf.js: o worker é carregado de `js/vendor/` (mesma origem); com `'self'` basta. Se o build gerar o worker como `blob:`, a regra `blob:` já cobre.
