# Arquitetura

> Documento vivo. Atualizado a cada etapa que muda a estrutura. Decisões detalhadas ficam em [`adr/`](adr/).

## Visão geral
- App Nextcloud clássico (PHP 8.2+, `OCA\BimCde`) com frontend Vue 3 + `@nextcloud/vue` 9 (Vite).
- Alvo: Nextcloud 35. Sem dependência do app Group Folders.
- Os arquivos das obras ficam no storage normal de uma **conta dona** dedicada (`cde`). As permissões principais são **compartilhamentos nativos** criados e gerenciados pelo app (camada 1). Uma máscara de storage opcional (camada 2) depende do ADR-001.
- Transições de estado (ISO 19650) são **cópias verificadas por checksum**, executadas pelo app como a conta dona, com auditoria imutável.
- Não há API externa na v1. As rotas servem apenas à interface do próprio app (sessão + CSRF).

## Estrutura de código

```
appinfo/info.xml          metadados do app (id bimcde, NC 35, PHP 8.3–8.5, navegação)
lib/                      PHP, namespace OCA\BimCde (autoload pelo Nextcloud: OCA\BimCde\X → lib/X.php)
  AppInfo/Application.php IBootstrap: registro de serviços/listeners (register) e boot
  Controller/             controllers; rotas declaradas por atributo (#[FrontpageRoute], #[ApiRoute])
templates/main.php        casca HTML da SPA (div#bimcde-app)
src/                      frontend Vue 3 + TypeScript (@nextcloud/vue 9)
  main.ts                 entrada da página principal → js/bimcde-main.mjs + css/bimcde-main.css
  App.vue                 raiz da SPA
img/app.svg, app-dark.svg ícone do menu (branco) e variante escura
l10n/                     traduções compiladas (pt_BR.js/.json); pipeline de extração na etapa 0.7
tests/
  e2e/                    Playwright contra a instância de dev (smoke, fluxos)
  fixtures/               IFC/PDF próprios (CC0), gerados por dev/tools/gen-fixtures.py
  Unit/, Integration/     PHPUnit (configurados na etapa 0.6)
dev/                      scripts da instância de dev, seed, hooks e ferramentas
docs/                     plano, pesquisas, ADRs, guias, relatórios de teste
```

**Build:** `@nextcloud/vite-config` (`createAppConfig`) gera `js/bimcde-<entrada>.mjs` e `css/bimcde-<entrada>.css`. O JS **não** injeta o CSS: cada controller que adiciona um script com `Util::addScript()` também chama `Util::addStyle()` com o mesmo nome. `js/` e `css/` não são versionados; o pacote da App Store é gerado por `make appstore`.

**Ferramentas:** npm **11** (o npm 10 quebra ao resolver as peers do jsdom/vitest; use `npx -y npm@11 …` se o npm do sistema for o 10), composer 2, PHP 8.3+.

## Modelo de dados
_A preencher na etapa 1.1._

## Permissões
_A preencher nas etapas 1.3 e 1.6. Ver também `docs/permissions.md`._
