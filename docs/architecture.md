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
  Command/                comandos occ bimcde:* (registrados em appinfo/info.xml, base comum Command/Base)
  Controller/             controllers; rotas declaradas por atributo (#[FrontpageRoute], #[ApiRoute])
  Dto/                    conversão de entidades para as respostas da API (formatos em lib/ResponseDefinitions.php)
  Db/                     entidades (OCP Entity) e mappers (QBMapper) das tabelas bimcde_*
  Listener/               listeners de eventos do Nextcloud (montagens, grupos, máscara)
  Migration/              migrations (imutáveis depois de mergeadas)
  Service/                regras de negócio (obras, participações, legado, máscara, auditoria)
  Storage/                máscara de storage (camada 2); ÚNICO lugar com API privada OC\
templates/main.php        casca HTML da SPA (div#bimcde-app)
src/                      frontend Vue 3 + TypeScript (@nextcloud/vue 9)
  main.ts                 entrada da página principal → js/bimcde-main.mjs + css/bimcde-main.css
  App.vue                 raiz da SPA
  files.ts                entrada da aba CDE no app Arquivos → js/bimcde-files.mjs + css/bimcde-files.css
  files/                  aba da barra lateral: element.ts (Custom Element) e SidebarTab.vue
img/app.svg, app-dark.svg ícone do menu (branco) e variante escura
l10n/                     traduções compiladas (pt_BR.js/.json); pipeline de extração na etapa 0.7
tests/
  e2e/                    Playwright contra a instância de dev (smoke, fluxos)
  fixtures/               IFC/PDF próprios (CC0), gerados por dev/tools/gen-fixtures.py
  Unit/                   PHPUnit sem servidor (stubs nextcloud/ocp)
  Server/                 PHPUnit com o Nextcloud carregado e banco real (dev/tools/test-server.sh, como www-data)
  Integration/            PHPUnit via HTTP (WebDAV/OCS) contra a instância
  stubs/                  stubs das classes privadas do NC para o Psalm (dev/tools/gen-psalm-stubs.py) e do evento do app Files (files-app.php, etapa 1.8)
dev/                      scripts da instância de dev, seed, hooks e ferramentas
docs/                     plano, pesquisas, ADRs, guias, relatórios de teste
```

**Build:** `@nextcloud/vite-config` (`createAppConfig`) gera `js/bimcde-<entrada>.mjs` e `css/bimcde-<entrada>.css`. O JS **não** injeta o CSS: cada controller que adiciona um script com `Util::addScript()` também chama `Util::addStyle()` com o mesmo nome. `js/` e `css/` não são versionados; o pacote da App Store é gerado por `make appstore`.

**Ferramentas:** npm **11** (o npm 10 quebra ao resolver as peers do jsdom/vitest; use `npx -y npm@11 …` se o npm do sistema for o 10), composer 2, PHP 8.3+.

## Modelo de dados

Migration `lib/Migration/Version000100Date20261210000000.php` (etapa 1.1). Convenções:
- prefixo `bimcde_`, nomes ≤ 27 caracteres, colunas em snake_case e chave `id` BIGINT autoincremento;
- datas em segundos Unix (BIGINT);
- **sem chaves estrangeiras** (convenção do Nextcloud): a integridade fica com os serviços e com `occ bimcde:repair` (1.4);
- regras do Oracle: NOT NULL sem default `''`/`0`, `path` da raiz = `NULL`, textos longos em TEXT;
- JSON em `Types::JSON`.

| Tabela | Entidade | Conteúdo | Índices |
|---|---|---|---|
| `bimcde_projects` | `Project` | obra: `code` (único), `name`, `status` (active/closed), `mode` (iso/legacy), `owner_uid` (conta de serviço), `root_fileid`/`root_path`, `wip_fileid`, `template`/`settings` (JSON), criação | `bimcde_proj_code` (único) |
| `bimcde_teams` | `Team` | equipe de tarefa: `code`, `name`, `organization`, `discipline_code`, `wip_fileid`, `group_id` gerenciado | (`project_id`, `code`) único |
| `bimcde_members` | `Member` | participação de usuário ou grupo (`principal_type`/`principal_id`), `role`, `team_id`; encerrar = `ended_at`/`ended_by`/`end_reason` (nunca apaga) | (`project_id`, `principal_id`), (`principal_type`, `principal_id`), `team_id` |
| `bimcde_shares` | `ProjectShare` | shares nativos criados pelo app: `kind` (root/published/wip/mgmt/ref), `nc_share_id`, `group_id`, `permissions` | `project_id`, `nc_share_id` |
| `bimcde_acl_rules` | `AclRule` | regras da camada 2 (ADR-001): papel e/ou equipe, `path` relativo, `permissions` | `project_id` |
| `bimcde_audit` | `AuditEntry` | auditoria **somente inserção** (o mapper recusa update/delete): ator, ação, objeto, `data` JSON | (`project_id`, `created_at`) |

**Armadilha do `Entity`:** o setter ignora um valor igual ao atual. Por isso os construtores marcam como alterados os campos com valor inicial não nulo; sem isso, eles ficariam fora do INSERT (LESSONS [1.1]).

## Permissões
Duas camadas (D3, ADR-001). A camada 1 (shares nativos de grupo, etapa 1.3) é o modelo principal e não depende do app para valer. A camada 2 (máscara de storage, etapa 1.6) só **retira** permissões dentro de um share, em obras legadas e regras finas.

### Criação de obra e participações (etapa 1.3, camada 1)
| Classe | Papel |
|---|---|
| `Service\ProjectService` | `create()` e `addTeam()`: pastas na conta de serviço, grupos gerenciados, shares nativos de grupo, linhas e auditoria. Compensação explícita em vez de transação (ADR-003). |
| `Service\MemberService` | `add()` e `end()` (encerrar participação; o registro nunca é apagado). Depois de cada mudança, ressincroniza os grupos. |
| `Service\GroupSyncService` | composição **derivada** dos grupos `bimcde-<id>-*` a partir das participações ativas (grupos do NC são expandidos); recoloca as montagens em `/CDE/…` com `moveShare`. |
| `Service\ManagedGroups` | nomes dos grupos e grupos por papel. |
| `Service\ServiceAccount`, `TemplateService`, `Model\ProjectTemplate` | conta dona (`service_account`, padrão `cde`) e templates `lib/Resources/templates/iso-ptbr.json` / `iso-en.json`. |
| `Listener\MountPointListener` | `VerifyMountPointEvent`: cria `/CDE` na home do membro para os shares da conta de serviço. |
| `Listener\GroupMembershipListener` | `UserAdded/RemovedEvent`: audita mudanças manuais em grupos `bimcde-*` e ressincroniza as obras quando muda um grupo que é participante. |

Estrutura criada (nomes do template `iso-ptbr`):
```
cde:/CDE/<CÓDIGO>/
   WIP/<EQ>/                 → share RW (sem SHARE) para bimcde-<id>-eq-<EQ>
   _STAGING/                 → nunca compartilhado
   Obra/                     → share READ para bimcde-<id>-membros
      00_GESTAO/             → share RW para bimcde-<id>-papel-admin e -papel-lead (padrão; editável, ADR-011)
      01_COMPARTILHADO/<EQ>/
      02_PUBLICADO/<EQ>/     (02_PUBLICADO → share READ para bimcde-<id>-leitores)
      03_ARQUIVADO/<EQ>/
      04_REFERENCIA/         → share RW para bimcde-<id>-papel-admin e -papel-lead (padrão; editável, ADR-011)
```
Grupos por papel: `reader` → leitores; os demais → membros; cada papel com algum share configurado na aba Permissões → também `bimcde-<id>-papel-<papel>` (por padrão só `admin` e `lead`, que escrevem em Gestão e Referência; ADR-011); `team_lead` e `team_member` → também o grupo da equipe. A conta de serviço é membro de todos (ADR-003) e não recebe montagem. Cada membro vê as montagens em `/CDE/<CÓDIGO> – CDE`, `– Publicado`, `– Gestão`, `– Referência` e `– Em andamento – <EQ>`.

Ordem da criação: validações e conflitos **antes** de qualquer efeito → linha da obra (o código único protege contra corrida) → pastas → grupos → shares (com linha em `bimcde_shares`) → equipes → auditoria `project.created`. Em qualquer falha, a compensação desfaz tudo em ordem inversa e audita `project.create_failed`.

### Comandos `occ`, diagnóstico e reparo (etapa 1.4)

- `lib/Command/*` são finos: leem argumentos, chamam um serviço e traduzem `ProjectException` em mensagem + saída 1. O ator da auditoria é `occ`.
- `StructureBuilder` concentra as operações de baixo nível (pasta, grupo gerenciado, share nativo, rótulos e caminhos por tipo de share). A criação (`ProjectService`, com compensação) e o reparo (`RepairService`, sem compensação) usam o mesmo código, de modo que o reparo recria exatamente o que a criação cria.
- `RepairService` segue a ordem pastas → grupos → shares → composição dos grupos (`GroupSyncService::sync($pid, apply: false)` no dry-run) → montagens (`misplacedMounts`). Cada passo depende do anterior. Um share recriado é posicionado em `/CDE/…` para quem já está no grupo (`placeShareForGroup`), pelo mesmo motivo do achado 2 do ADR-003.
- `AccessCheckService` não calcula a permissão efetiva: ele pergunta ao Nextcloud (`getUserFolder($uid)->getFirstNodeById`) e usa os dados do app só para explicar a origem.
- Obras legadas (ADR-004, `LegacyService`) são ignoradas pelo sync e pelo reparo, porque não têm grupos gerenciados. A raiz delas é a pasta registrada na home do dono (`StructureBuilder::projectRoot`), e as pastas estruturais vêm do mapa de equipes (`ProjectService::structuralPaths`). O `access:check` lista, como camada 1, os shares que o dono fez da pasta, de uma pasta acima dela ou de uma pasta abaixo dela até o caminho consultado.
- A migração (`LegacyService::migrate`) copia arquivo a arquivo (`File::copy`) e confere o sha256 com `File::hash`. Uma cópia divergente é apagada; a origem, nunca.

### API interna (etapa 1.5)

- `ProjectApiController` (OCS, rotas por `#[ApiRoute]`) é fino: autoriza com o `ProjectAccessService`, chama os mesmos serviços dos comandos `occ` e traduz `ProjectException`/`AccessDeniedException` em 400/403/404/409. Obra inexistente e obra sem acesso dão o mesmo 403.
- Respostas montadas em `Dto` com os tipos de `ResponseDefinitions` (lidos pelo `openapi-extractor` e pelo Psalm). Nada interno (ids de arquivo, caminhos na conta de serviço, template) sai na API.
- Contrato e exemplos em [`api.md`](api.md); não é API pública (D5).

### Máscara de storage (etapa 1.6, camada 2)
Algoritmo, diagramas e exemplos em [`permissions.md`](permissions.md); decisões no adendo do ADR-001.

| Classe | Papel |
|---|---|
| `Listener\FileSystemSetupListener` | `BeforeFileSystemSetupEvent`: registra o wrapper `bimcde_mask` (prioridade 0) nas montagens de share (`ISharedStorage`). |
| `Storage\ProjectMountResolver` | só OCP. Decide se a montagem precisa de máscara (o dono do share tem obra legada mascarada?) e monta a `MaskPolicy` com o carregamento preguiçoso das ligações share ↔ obra (fileid, relação, regras, sujeitos). Memo de obras por requisição; nada em cache entre requisições. |
| `Storage\MaskPolicy` | PHP puro: `maskFor(caminho no share)`; relação dentro/contém, pastas acima da obra, SHARE retirado, *fail-closed*. |
| `Storage\PermissionMaskWrapper`, `Storage\MaskedCache` | API privada (`OC\Files\Storage\Wrapper\Wrapper`, `CacheWrapper`), isolada aqui: aplicam a máscara nas permissões exibidas e nas operações de escrita. |
| `Service\AclService` | liga/desliga a máscara (`settings.mask`), lista os shares que ela não alcança, grava e remove regras (`bimcde_acl_rules`), com auditoria. |
| `Command\ProjectMask`, `AclSet`, `AclList` | `bimcde:project:mask`, `bimcde:acl:set`, `bimcde:acl:list`. |

O Psalm checa `lib/Storage/` com stubs das classes privadas gerados do código do NC 35 (`dev/tools/gen-psalm-stubs.py` → `tests/stubs/oc-private.php`). Regenere ao mudar de versão do Nextcloud.

### Serviços de domínio (etapa 1.2)
| Classe | Papel |
|---|---|
| `Model\Role` | enum dos papéis por obra (`admin`, `appointing`, `lead`, `team_lead`, `team_member`, `reader`). Os códigos são gravados no banco e não mudam. |
| `Model\Permission` | bits iguais a `OCP\Constants::PERMISSION_*`, `READ_ONLY = READ\|SHARE`, `has()` e `toDav()` (letras do `oc:permissions`, para o simulador). |
| `Service\ProjectAccessService` | papéis do usuário numa obra a partir das participações ativas, diretas ou por grupo (`IGroupManager`). `assertMember`/`assertRole` lançam `AccessDeniedException`. Ser admin do Nextcloud **não** dá papel. Papel desconhecido no banco não concede nada. Cache por requisição (`clearCache()` depois de alterar participações). |
| `Service\PathRuleResolver` | PHP puro: permissões efetivas da camada 2 para um caminho relativo à raiz da obra. |
| `Service\AuditService` | grava na auditoria (somente inserção); guarda o uid do ator, nunca o nome (R-19). |

### Algoritmo do `PathRuleResolver`
1. **Normaliza** o caminho: `\` vira `/`, barras duplicadas e `.` somem, Unicode em NFC (acentos digitados em NFD casam com as regras). `..` e byte nulo lançam `PathTraversalException`. A raiz da obra é `''`.
2. **Sujeitos** do usuário (`subjectsFor`): para cada participação, `role:<papel>`; com equipe, também `team:<id>` e `role:<papel>@team:<id>`.
3. Para cada sujeito, vale a regra de **prefixo mais longo** que casa (`path === regra` ou começa com `regra/`; a regra `''` casa tudo). `ELE` não casa `ELE2/`. Duas regras do mesmo sujeito no mesmo caminho somam bits.
4. O resultado é o **OR** dos sujeitos. Sem nenhuma regra aplicável, vale o padrão (`READ`).
5. `READ` é sempre mantido: a camada 2 só tira escrita; quem não pode ver fica fora do share (camada 1).
6. **Pastas estruturais** (raiz + lista do template) perdem `UPDATE` e `DELETE`: não podem ser excluídas nem renomeadas, mas mantêm `CREATE` se a regra der. Em pasta, `UPDATE` = renomear, e o DAV só responde 403 (em vez de 500) se a permissão exibida já for coerente (ADR-001, achado 2).

Exemplo (obra legada, regras `role:team_member '' → READ|SHARE` e `team:1 'ELE' → RW`, estruturais `ELE`, `ARQ`):

| Caminho | Membro da equipe 1 | Membro da equipe 2 |
|---|---|---|
| `''` (raiz) | `READ\|SHARE` | `READ\|SHARE` |
| `ELE` | `READ\|CREATE\|SHARE` | `READ\|SHARE` |
| `ELE/planta.ifc` | tudo | `READ\|SHARE` |
| `ELE2/x.pdf` | `READ\|SHARE` | `READ\|SHARE` |

O modo legado retira `SHARE` (ADR-001, achado 3); isso fica a cargo da máscara, não do resolvedor. Mais detalhes, com diagramas, em [`permissions.md`](permissions.md).

## Interface (1.7)

A SPA (`src/`, Vue 3 + TypeScript) é só cliente: não decide permissão. Toda regra de acesso vem do
servidor, e a tela apenas esconde o que a API recusaria (por exemplo, o botão "Nova obra" só aparece
quando `canCreate` é verdadeiro).

```
src/
  main.ts                 entrada: monta a SPA, lê o estado inicial (config) entregue pelo PageController
  App.vue                 casca: menu e área de conteúdo
  router.ts               rotas: lista de obras, assistente e página da obra (abas)
  types.ts                tipos dos objetos da API (espelham lib/ResponseDefinitions.php)
  services/
    api.ts                único ponto de chamada à API OCS (cabeçalho OCS-APIRequest, envelope ocs.data)
    store.ts              estado compartilhado (obras carregadas, configuração, usuário)
    labels.ts             rótulos de papéis, permissões e ações de auditoria (en e pt_BR)
    csv.ts                exportação da auditoria (BOM, páginas de 200, neutraliza =, +, -, @)
    validation.ts         regras de código, nome e formulário (espelham as da API)
  views/
    ProjectList.vue       cartões das obras; botão "Nova obra" com canCreate
    ProjectWizard.vue     assistente em 5 passos: Dados, Estrutura, Equipes, Membros, Revisão
    ProjectView.vue       página da obra com as abas abaixo
    MembersTab.vue        tabela de participações, encerrar com motivo
    TeamsTab.vue          lista de equipes; formulário só para admin em obra ISO
    PermissionsTab.vue    matriz (ISO) ou regras da máscara (legada) e simulador
    AuditTab.vue          auditoria paginada de 50 em 50 (só admin)
  components/
    MemberForm.vue        formulário de adicionar participação
    PrincipalSelect.vue   busca de contas e grupos do Nextcloud
    AccessSimulator.vue   simulador: caminho e pessoa, permissão efetiva e origem
  *.spec.ts               testes do Vitest (labels, csv, assistente, matriz)
```

**Fluxo dos dados:** a página principal recebe `config` = `{canCreate, templates:[{id, teams}]}` do
`PageController`. Cada tela chama `services/api.ts`, que chama as rotas de `ProjectApiController`
(`/ocs/v2.php/apps/bimcde/api/v1`) e devolve o conteúdo de `ocs.data`. O `store.ts` guarda o resultado
e as abas leem dele. Erros da API viram mensagem no idioma de quem chamou. O assistente chama a API
em sequência (obra, equipes, membros); se uma chamada falha no meio, vai para a obra criada e avisa
o que faltou.

**Backend da etapa 1.7:**

| Classe | Papel |
|---|---|
| `Service\ProjectCreators` | `canCreate(uid)`: administrador do Nextcloud ou membro de um grupo listado em `project_creators`. Usado pela rota de criação e pelo `config` da página. |
| `Service\PermissionMatrixService` | monta a matriz de permissões da obra para `GET …/permissions`: colunas e linhas em obra ISO (shares e grupos gerenciados), regras da máscara em obra legada. |
| `Service\AclService` | `setRule`/`removeRule` usados pelas rotas `PUT`/`DELETE …/rules`; grava a auditoria `acl.set` e `acl.removed`. |

Rotas e contratos em [`api.md`](api.md). Telas e capturas em [`test-reports/1.7.md`](test-reports/1.7.md).

## Aba do Files (1.8)

A aba "CDE" aparece na barra lateral do app Arquivos, ao lado de Detalhes. Ela só mostra o contexto
CDE do arquivo selecionado (obra, área, equipe, papel e acesso) e não altera nada.

| Classe / arquivo | Papel |
|---|---|
| `Listener\LoadSidebarListener` | escuta `OCA\Files\Event\LoadSidebar` (o mesmo padrão do app files_versions do NC 35) e chama `Util::addInitScript('bimcde', 'bimcde-files')`. Registrado em `Application`. |
| `src/files.ts` | entrada Vite `files` → `js/bimcde-files.mjs`; chama `registerSidebarTab` (`@nextcloud/files`): id `bimcde`, nome "CDE", ícone `mdiCubeOutline`, ordem 50, tagName `bimcde-files-sidebar-tab`. |
| `src/files/element.ts` | define o Custom Element à mão, **sem shadow DOM**, e monta um app Vue na própria árvore. Assim a aba herda o CSS global do Nextcloud. |
| `src/files/SidebarTab.vue` | mostra Obra, Área, Equipe, Seu papel e Seu acesso, ou o estado vazio "Fora de obra CDE". Só consulta o servidor quando a aba está ativa e ignora respostas antigas se o usuário troca de arquivo. |
| `Controller\FileApiController` | rota `GET …/files/{fileId}/context` (só sessão + OCS-APIRequest). |
| `Service\FileContextService` | resolve o contexto (abaixo). |

**Fluxo:** `LoadSidebar` → `Util::addInitScript` carrega `bimcde-files.mjs` → `registerSidebarTab`
cria o Custom Element na barra lateral → ao abrir a aba, o componente chama a API → o controller
chama `FileContextService::resolve(uid, fileId)`.

`resolve()` segue esta ordem:
1. Procura o `fileId` na **própria home** do usuário (`getUserFolder(uid)->getFirstNodeById`). Se ele
   não vê o item, devolve `null` e a API responde 404, sem revelar se o item existe.
2. Procura, entre as obras de que o usuário participa (`ProjectAccessService::projectIdsOf`), a que
   contém o item: `StructureBuilder::projectRoot` + `getFirstNodeById` + `getRelativePath`.
3. Classifica a área pelo template: `WIP/<EQ>` → `wip` + equipe; `_STAGING` → `staging`;
   `Obra/<área>/<EQ>` → `mgmt`, `shared`, `published`, `archived` ou `reference` (equipe nas três
   áreas por equipe); a pasta `Obra` → `root`. Em obra legada, a área é `legacy` e a equipe vem da
   regra de prefixo mais longo do mapa de pastas. Qualquer outro caminho → `null`.
4. Devolve os papéis do usuário, as permissões efetivas calculadas pelo Nextcloud (já com a máscara)
   e `canWrite`. Item fora de obra: `inProject=false`.

Decisões: o `fileId` nunca é confiado do cliente (LESSONS 8), e a procura começa pela home do
próprio usuário, por isso um item que ele não vê não vaza nem pela aba nem pela API. O Custom Element
é manual (LESSONS [1.8]). O script só é baixado quando a aba abre: `bimcde-files.mjs` tem 50 KB gzip
e `bimcde-main` não mudou.

Contrato em [`api.md`](api.md). Testes e capturas em [`test-reports/1.8.md`](test-reports/1.8.md).

## Eventos e segurança (1.9)

Listeners que reagem ao que acontece fora do app (exclusão de conta ou grupo, login, compartilhamento) e a proteção da conta de serviço. Pesquisa de base em [`research/nc35-security-1.9.md`](research/nc35-security-1.9.md); guia do administrador em [`admin-guide/pt_BR/conta-dona.md`](admin-guide/pt_BR/conta-dona.md).

| Classe / arquivo | Papel |
|---|---|
| `Listener\ProjectLifecycleListener` | `UserDeletedEvent`: encerra as participações ativas da conta (motivo `user_deleted`). `GroupDeletedEvent` (prioridade -100, para rodar depois de o core apagar os shares do grupo): se for grupo `bimcde-*`, grava `group.deleted_external` e roda o reparo da obra, que recria o grupo e os compartilhamentos; se for um grupo comum que era principal de participações, encerra-as (motivo `group_deleted`). Ignora exclusões feitas pela própria compensação (`Compensation::isRollingBack`). Falhas são registradas e não interrompem a exclusão. |
| `Listener\SensitiveShareListener` | `RestrictInteractionEvent`: lista de permitidos (só usuário e grupo internos passam); qualquer outro destinatário é recusado quando o item está numa obra sensível. `Listener\SensitiveDirectDownloadListener` faz o mesmo com o link de download direto (`BeforeDirectFileDownloadEvent`). Lança `InteractionRestrictedException`, cuja mensagem traduzida chega ao usuário. Se a checagem falhar, bloqueia. |
| `Service\SensitiveProjectService` | flag `settings['sensitive']` da obra; decide se um `fileId` está dentro (ou é ancestral) da pasta de uma obra sensível (a pasta é achada pelo `root_fileid`, que resiste a renomear; uma pasta ausente só ignora aquela obra); grava `project.sensitive_*` e `share.blocked_sensitive`. |
| `Listener\ProtectedAccountLoginListener` | `BeforeUserLoggedInEvent` e `BeforeUserLoggedInWithCookieEvent` (prioridade −100): recusa o login de conta protegida antes da senha ser conferida. `UserLoggedInEvent` e `UserLoggedInWithCookieEvent`: encerra a sessão, caso o login tenha passado. Auditoria `account.login_blocked`, no máximo uma por minuto por conta. |
| `Service\ProtectedAccounts` | lista `protected_accounts` (config do app). Compara uid e e-mail sem diferenciar maiúsculas. |
| `Service\ServiceAccountHardening` | protege a conta: senha aleatória descartada, e-mail removido, tokens revogados, inclusão na lista e gravação da linha de base (impressão digital do hash e último login). `status()` é usado pelo setup check. |
| `Service\ServiceAccount` | conta de serviço (UID em `service_account`, padrão `cde`). |
| `BackgroundJob\RevokeProtectedTokensJob` | `TimedJob` de hora em hora (declarado em `appinfo/info.xml`): revoga os tokens das contas protegidas. |
| `SetupCheck\ServiceAccountCheck` | verificação de categoria `security`: erro para conta inexistente, desativada, não local, em grupo excluído de compartilhar, sem versões ou lixeira, ou com senha/login depois da proteção; aviso para proteção incompleta, cota, retenção menor que 30 dias, AppAPI ativo ou máscara em obra legada. Só lê. |
| `Command\ServiceAccountHarden`, `Command\ProjectSensitive` | `occ bimcde:service-account:harden` e `occ bimcde:project:sensitive`. |

**Pontos de atenção:**
- O bloqueio de login fica antes da senha, então a resposta não depende de ela estar certa. Os códigos HTTP variam por canal (ver o guia do administrador).
- O veto de compartilhamento usa `RestrictInteractionEvent`, não `BeforeShareCreatedEvent`: a exceção deste último é engolida e a mensagem não chega ao usuário.
- Compartilhamentos com os grupos `bimcde-*` do próprio app continuam permitidos na obra sensível, senão a criação e o encerramento de obras quebrariam.
- Não há API privada fora de `lib/Storage/` (verificado por `dev/tools/check-private-api.sh`).

Testes em [`test-reports/1.9.md`](test-reports/1.9.md).

## Trava de exclusão, lixeira e backup (1.10)

A trava protege a conta de serviço (R-01) contra exclusão por qualquer caminho que passe pelo `User::delete()`. A lixeira da obra dá ao administrador da obra e ao líder de equipe um caminho de recuperação que não depende de backup. Pesquisa de base em [`research/nc35-trash-1.10.md`](research/nc35-trash-1.10.md); guia do administrador em [`admin-guide/pt_BR/conta-dona.md`](admin-guide/pt_BR/conta-dona.md), seção 7.

| Classe / arquivo | Papel |
|---|---|
| `Listener\ProtectedAccountDeletionListener` | `BeforeUserDeletedEvent` com prioridade 1000, antes da limpeza de lixeira e de arquivos do core. Se a conta é protegida (a de serviço sempre; as de `protected_accounts` também) e não há liberação válida, aborta a exclusão antes de qualquer efeito. Audita `account.deletion_blocked` e notifica os administradores. |
| `Listener\AppDisabledListener` | `AppDisableEvent` do próprio app. Com o app desativado a trava acima deixa de existir e o Nextcloud não oferece outro meio de proteger a conta; o listener só deixa rastro: `app.disabled` na auditoria global (quem desativou e as contas sem proteção) e mensagem crítica no log, e grava `disabled_at` (início da janela para a reconciliação, ADR-010). Não roda se o app não estava carregado (ex.: desativação automática numa atualização do Nextcloud). |
| `Service\ReconciliationService`, `Migration\ReconcileAfterEnable`, `BackgroundJob\ReconcileJob`, `BackgroundJob\HeartbeatJob` | Reconciliação ao reabilitar ou atualizar o app (P.1, ADR-010). O passo `post-migration` registra a janela (`disabled_at` ou último sinal do `HeartbeatJob`) e agenda `ReconcileJob`, que roda `repair` corrigindo e a verificação de integridade nas obras ISO e lista os arquivos alterados nas legadas (`LegacyChangeScanner`). Resumo em `reconcile_last`, setup check `ReconciliationCheck` e notificação `app_reconciled`. |
| `Service\ProtectionUnlockService` | destrava em duas etapas, só pelo terminal. `request()` (`occ bimcde:protection:unlock`) exige motivo, grava um pedido e devolve um código de 12 caracteres (só o hash fica guardado). A confirmação (`occ bimcde:protection:confirm`) grava a liberação por 10 minutos, para uma exclusão da conta. Qualquer tentativa de exclusão consome a liberação. Auditoria: `account.unlock_requested`, `account.deletion_allowed`. |
| `Command\ProtectionUnlock`, `Command\ProtectionConfirm`, `Command\BackupMarkVerified` | comandos `occ` finos: leem argumentos e chamam o serviço. |
| `Service\TrashGateway` | acesso à lixeira da conta de serviço pela API `ITrashManager`. Essa API é do app `files_trashbin`, **não** da OCP: não há garantia entre versões e ela deve ser revisada a cada versão maior do Nextcloud. |
| `Service\ProjectTrashService` | lista os itens da lixeira da obra com escopo por papel (administrador: todo o WIP; líder: a pasta da própria equipe; outros: 403). Recebe só `trashName` e `fileId` do cliente e resolve o item no servidor (anti-IDOR). O pedido de restauração enfileira `RestoreTrashItemJob`, audita `trash.restore_requested` e a execução audita `trash.restore_done` ou `trash.restore_failed`. A execução recria a pasta pai dentro do WIP se ela sumiu, nunca sobrescreve (nome existente vira "nome (restored).ext") e notifica o solicitante. Obra encerrada não restaura. |
| `BackgroundJob\RestoreTrashItemJob` | `QueuedJob` que executa a restauração como a conta de serviço. Precisa do cron do sistema: o `files_trashbin` usa o usuário da **sessão PHP** (`OC_User::getUser()`), então a restauração não pode trocar a sessão de uma requisição web. Em modo AJAX ou webcron o job se reagenda sem restaurar. |
| `Controller\TrashApiController` | rotas OCS internas (`GET` e `POST …/projects/{id}/trash`, em [`api.md`](api.md)). Só para a interface do app. Obra inexistente e sem acesso dão a mesma resposta. |
| `SetupCheck\BackupCheck` | verificação "CDE BIM: backup restoration test": aviso se o teste de restauração nunca foi registrado ou se o último registro tem mais de 180 dias. A data é gravada por `occ bimcde:backup:mark-verified`. |

**Decisões:**
- A restauração é assíncrona e feita pela conta de serviço no cron, e não numa requisição web: trocar o usuário da sessão PHP para `cde` gravaria a identidade da conta de serviço na sessão do navegador de quem pediu (escalada de privilégio em requisições paralelas). Ver [LESSONS 1.10].
- A aba "Lixeira da obra" só aparece em obras ISO. Na API, obra legada recebe 400.
- Por limitação do core, mover um item do WIP para fora do share não passa pela lixeira (ver o guia do usuário). Essa brecha não é coberta pela trava nem pela lixeira.

## Página do visualizador (2.1)

- Rota `GET /apps/bimcde/viewer` (`PageController::viewer`, exige login). Página própria em tela cheia, não o modal do app Viewer (D6), para controlar CSP, WASM e workers.
- **CSP só nesta resposta** (`ContentSecurityPolicy` no `TemplateResponse`): `allowEvalWasm()` (`'wasm-unsafe-eval'`) e `worker-src 'self' blob:`. As outras páginas do app e do Nextcloud não mudam. Teste: `ViewerPageTest` e `tests/e2e/viewer.spec.ts`.
- **Nada de CDN.** O worker de fragments (`fragments-worker.mjs`), o `web-ifc.wasm` e o worker do pdf.js (`pdf.worker.mjs`) são copiados de `node_modules` para `js/vendor/` pelo `vite-plugin-static-copy` (ver `vite.config.ts`) e servidos da mesma origem. `IfcEngine` desliga o `autoSetWasm` da That Open, que baixaria de `unpkg.com`. O e2e falha se houver requisição a host externo.
- **Bundle separado.** `src/viewer.ts` gera `bimcde-viewer.mjs` (three.js, That Open e web-ifc). O `bimcde-main` não os carrega (86 KB gz; o do viewer tem ~830 KB gz e só é baixado nesta página).
- **Estado inicial `viewer`:** `project` (código saneado `[A-Za-z0-9-]{1,32}`, em maiúsculas), `files` (IDs inteiros positivos, sem repetição, no máximo 20) e `assetBase` (URL de `js/vendor`). A autorização de cada arquivo é verificada pelas rotas de conteúdo (2.2), não por esta página.
- Versões exatas (sem `^`) no `package.json`: a API da That Open muda entre minors. Conferidas como as últimas do npm em 2026-12-05.

## Carga de IFC e cache de fragments (2.2)

**Fluxo no navegador** (`src/viewer/engine/modelLoader.ts`, testado sem WebGL por `modelLoader.spec.ts`):
1. `GET …/files/{id}/fragments`: se há `.frag` em cache para a versão atual do arquivo, `fragments.core.load(buffer)` e pronto (sem baixar nem converter o IFC).
2. Sem cache (404) ou com cache que não abre, `GET …/files/{id}/content` (progresso do download), `IfcLoader.load` (conversão no navegador, com o WASM local) e **depois de mostrar o modelo** `PUT …/fragments?etag=` com `model.getBuffer(false)` em segundo plano. Falhar em guardar o cache nunca incomoda quem já vê o modelo.
3. O botão "Recarregar do IFC original" ignora o cache (defesa contra um `.frag` ruim).

**Servidor** (`FragmentController`, `FragmentCacheService`; rotas internas, sessão + CSRF, `#[OpenAPI(scope: IGNORE)]` porque a resposta é binária):
- O `fileId` vem do cliente e é resolvido em `getUserFolder($uid)->getFirstNodeById()`; quem não enxerga o arquivo recebe **404 igual a um arquivo inexistente** (conteúdo, leitura e gravação do cache).
- **Cache em `IAppData`**, numa pasta só (`fragments/`; o `ISimpleFolder` não lista subpastas), com o nome `<escopo>-<fileId>-<etag>-<tamanho>-<mtime>.frag` e um `.json` (quem gerou, quando, tamanho) gravado por último: sem o `.json` a entrada é ignorada. O etag sozinho não basta: o Nextcloud só troca o etag de um arquivo quando o mtime muda, então duas gravações no mesmo segundo manteriam o etag. Modificar o arquivo muda o token e invalida o cache sozinho.
- **Risco R-12 (envenenamento do cache).** Um `.frag` enviado por um usuário é exibido a outros. Por isso há dois escopos: `s` (compartilhado), alimentado só por quem tem UPDATE no arquivo de origem ou papel `admin`/`lead` na obra, e `u<sha256(uid)[0:32]>` (por usuário), para todos os demais que enxergam o arquivo. `GET` prefere o cache do próprio usuário e depois o compartilhado; o cache de um usuário nunca é lido por outro.
- **Gravação:** o `PUT` valida o etag (400 se não é `[A-Za-z0-9]{8,64}`, 409 se não é o atual), lê o corpo em fluxo para um `php://temp` conferindo o limite `fragments_max_mb` (padrão 512; 413 acima) e só então grava; corpo com menos de 16 bytes é 400. Limite de 10 gravações por minuto por usuário (`#[UserRateLimit]`) e cota total do cache **por usuário** (`fragments_user_max_mb`, padrão 2048 MB; o cache compartilhado não conta). Cada gravação no cache compartilhado vai para a trilha de auditoria da obra (`fragments.shared_stored`, com uid, etag e tamanho). `GET …/content` respeita o compartilhamento "somente visualização" (403 se o download está desligado) e só serve `.ifc`, `.pdf`, `.png` e `.jpg`.
- **Limpeza:** `FragmentsCleanupJob` (semanal) chama `purgeStale()`: remove entradas cujo arquivo foi excluído (inclusive na lixeira), mudou de versão ou sobrou de uma gravação interrompida.
- A página do viewer informa o resultado em atributos `data-*` de `#bimcde-viewer` (`data-load-source` = `cache`|`ifc`, `data-load-ms`, `data-models`, `data-cache-saved`, `data-model-error`), usados pelos testes e2e.

## Ferramentas do visualizador 3D (2.3)

O visualizador continua sem Vue: a interface é DOM puro (`src/viewer/ui/`, helper `h()` que só usa `textContent`, então nomes e propriedades vindos do IFC nunca são interpretados como HTML) e a lógica fica em módulos de `src/viewer/engine/tools/`, que recebem um `EngineContext` (modelos, câmera, canvas, cena, renderizador) em vez do `IfcEngine` inteiro. A parte sem three/DOM é pura e testada com vitest.

| Módulo | Função |
|---|---|
| `viewPresets.ts` | Posição da câmera nas vistas padrão (mundo Y-up: o IFC Z vira Y e o IFC Y vira -Z). |
| `Selection.ts` | Seleção por raio (`model.raycast`), destaque, ocultar/isolar/mostrar tudo. Guarda os itens ocultos (`hidden`) porque o fragments não informa isso de forma confiável (`getItemsByVisibility` mistura itens fora do enquadramento). |
| `properties.ts` | Converte `getItemsData` (atributos `{value,type}` e relação `IsDefinedBy` → `HasProperties`/`Quantities`) em linhas de painel. |
| `tree.ts` | Funde os nós de categoria e de item de `getSpatialStructure()` em Projeto › Terreno › Edifício › Pavimento › grupos por tipo › elementos, com os ids que têm geometria de cada ramo. |
| `Sections.ts` | Planos de corte alinhados aos eixos. O array de planos é entregue por referência ao renderizador (`clippingPlanes`) e a cada modelo (`useClippingPlanes`) e só é alterado no lugar. |
| `Measure.ts` + `measureMath.ts` | Distância, área (método de Newell, vale em qualquer plano) e volume (`getItemsVolume`); marcadores e linhas por cima da cena. |

- **Pronto vs. na lista.** `onItemSet` dispara quando o modelo entra na lista, antes de o worker responder consultas (`getSpatialStructure` dá "Model not found"). Por isso `IfcEngine.onReady` (depois do `loadModel`) é o gatilho da árvore.
- **Federação.** `GET /api/v1/models?project=` (`ProjectModelsService`): varre a pasta da obra como a conta dona, mas só devolve o que `getUserFolder($uid)->getFirstNodeById()` mostra com leitura; áreas e equipes vêm do `FileContextService::classify`. O carregamento de cada modelo segue o fluxo da 2.2 (cache de fragments, mesmas verificações). O primeiro modelo abre em isométrica; os seguintes enquadram o conjunto.
- **Ganchos de teste** (`data-*` em `#bimcde-viewer`): `data-selected`, `data-selected-guid`, `data-clip-planes`, `data-measurements`, `data-measure-mode`, `data-measure-pending`, `data-projection`, `data-models`; os botões usam `data-tool` e as abas `data-tab`/`data-panel`. Nada sensível; não há API de teste no `window`.
- **Unidades.** O web-ifc converte para metros; as medições saem em m, m² e m³.


## Visualizador de PDF e imagens (2.4)

`src/viewer.ts` virou um despachante de poucos bytes: pergunta o nome de cada arquivo pedido
(`GET /files/{id}/context`, campo `name`), classifica pela extensão (`fileKind.ts`) e carrega **sob
demanda** só o que precisa: `ifcPage.ts` (three.js e That Open, ~842 KB gz) para IFC, ou
`pdfPage.ts` (pdf.js, ~140 KB gz) para PDF e imagens. Se o contexto não responde, o arquivo é
tratado como IFC e o motor 3D mostra o erro da carga. Misturar IFC e PDF na mesma URL abre o 3D.

`src/viewer/pdf/PdfViewer.ts` (DOM puro, como o resto do visualizador):

- **Carga:** `fileApi.fetchContent` (a mesma rota `/content`, que só entrega o que o usuário enxerga) →
  `getDocument({ data })`. O worker, as fontes padrão, os CMaps e o WASM do pdf.js são servidos por
  `js/vendor` (copiados pelo `vite-plugin-static-copy`), na mesma origem; a CSP da página já permite
  `worker-src 'self' blob:`.
- **Páginas sob demanda:** cada página é um contêiner dimensionado de imediato e o canvas só é
  desenhado quando entra na janela de rolagem (`IntersectionObserver`, margem de 300 px). Zoom e
  rotação redesenham só as páginas visíveis. A resolução segue o `devicePixelRatio`, limitada a 16 M
  de pixels por canvas (`canvasRatio`) para não estourar a memória em prancha grande com zoom alto.
- **Camada de texto** (`TextLayer` do pdf.js): invisível e selecionável; a busca marca os trechos que
  contêm o termo (`.bimcde-pdf__hit`). O texto de todas as páginas é lido uma vez, na primeira busca,
  e a comparação ignora caixa e acentos (`foldText`).
- **Camada de marcações (fase 3):** um `<svg viewBox="0 0 1 1">` por página, sempre no espaço da
  página **sem rotação**; um `<g>` interno recebe a transformação da rotação (`overlayTransform`),
  então as marcações gravadas pela fase 3 continuam no lugar ao girar. `PdfViewer.overlayOf(página)`
  entrega o SVG.
- **Comparação:** com dois PDFs, a página atual das duas revisões vai para canvases temporários (a
  segunda ajustada à largura da primeira) e é composta num canvas só: `difference` (com
  `filter: invert(1)` no CSS, então igual = branco) ou `source-over` com opacidade.
- **Imagens:** `Blob` + `URL.createObjectURL` (revogada em `dispose`), zoom e rotação por CSS.
- **Contas puras testadas** (`pdfMath.ts`): limites e passo de zoom, rotação, ajuste à largura, busca,
  navegação entre páginas, razão do canvas e transformação do overlay.
- **Ganchos de teste** (`data-*` em `#bimcde-viewer`): `data-pdf-mode` (`pdf`|`image`), `data-pdf-state`,
  `data-pages`, `data-page`, `data-zoom`, `data-rotation`, `data-thumbnails`, `data-search-total`,
  `data-search-pages`, `data-compare`, `data-compare-mode`, `data-compare-rendered`, `data-image-size`.

## Pontos de entrada do visualizador (2.5)

- **Ação no Files** (`src/files.ts`, mesmo script da aba "CDE", carregado por `LoadSidebar`):
  `registerFileAction` com id `bimcde-open-viewer`, não padrão. `enabled` é síncrono, então decide só
  pelo que o Files informa: um único arquivo (não pasta), extensão `ifc|pdf|png|jpg|jpeg` e caminho
  sob `/CDE/` (onde o app monta as áreas de cada obra, ver 1.3). A decisão está em
  `src/files/viewerEntry.ts` (`canOpenInViewer`, testada). O `exec` abre
  `generateUrl('/apps/bimcde/viewer?files=<id>')` com `window.open(..., '_blank', 'noopener')`. Quem
  não enxerga o arquivo continua sem acesso: a autorização é a das rotas de conteúdo.
- **Obras legadas** ficam fora de `/CDE/`; para elas o acesso é pelo botão da obra ou pelo endereço.
- **Página da obra** (`ProjectView.vue`): `NcButton` com `href` para `viewerPath([], código)`, em nova
  aba. O visualizador abre na aba **Modelos** (lista de `GET /models?project=`); a escolha do que
  federar é do usuário, para não carregar centenas de MB sem querer.

## Fases 3 a 5: onde está cada parte

O detalhe de cada tema fica no documento dedicado; aqui, o mapa.

| Tema (etapas) | Documento | Classes principais |
|---|---|---|
| Apontamentos BCF (3.x) | [`bcf-model.md`](bcf-model.md) | `Service\Bcf\*`, `Controller\BcfController` |
| Notificações, Activity, prazos (4.x) | [`notifications.md`](notifications.md) | `Notification\*`, `Activity\*`, `BackgroundJob\DueDatesJob` |
| Contêineres, estados e revisões (5.1) | [`container-model.md`](container-model.md) | `Workflow\*`, `Model\ContainerState` |
| Nomenclatura (5.2) | [`naming.md`](naming.md) | `Naming\NamingValidator` |
| Fluxo de revisão, decisão A (5.3, 5.4, 5.7) | [`workflow.md`](workflow.md) | `Service\ReviewService`, `Service\ContainerHistoryService` |
| Pacotes de entrega, decisão B (5.5) | [`packages.md`](packages.md) | `Service\PackageService` |
| Arquivamento e retenção (5.6) | [`archive.md`](archive.md) | `Service\ArchiveService` |
| Plano de entregas (5.8), troca de metadados (5.9) | [`deliverables.md`](deliverables.md), [`metadata-exchange.md`](metadata-exchange.md) | `Service\DeliverableService`, `Spreadsheet\*` |
| Auditoria encadeada (5.10) | [`audit-chain.md`](audit-chain.md), [ADR-007](adr/ADR-007-auditoria-encadeada.md) | `Audit\AuditHasher`, `Audit\AuditChainVerifier`, `Service\AuditService` |
| Integridade dos arquivos (5.11) | [`integrity.md`](integrity.md), [ADR-008](adr/ADR-008-verificacao-integridade.md) | `Service\IntegrityService`, `Service\IntegrityStore`, `BackgroundJob\IntegrityJob`, `Command\IntegrityVerify`, `Command\ConsistencyCheck`, `Controller\IntegrityController` |

**Integridade (5.11) em uma frase:** `IntegrityService::verify()` percorre os contêineres da obra e compara a cópia vigente (compartilhada e publicada, achada pelo id do arquivo dentro da pasta da obra) com o `sha256` e o tamanho da decisão no registro imutável; `run()` guarda o resultado (`IntegrityStore`, configuração do app, sem tabela nova) e, quando o estado muda, audita (`integrity.failed`/`integrity.recovered`) e avisa os administradores; a barra lateral e a aba Auditoria só leem o resultado guardado.

## Instalação assistida (ADR-009)

Decisão e alternativas em [ADR-009](adr/ADR-009-instalacao-assistida.md); o passo a passo do administrador está em [`admin-guide/pt_BR/configuracao.md`](admin-guide/pt_BR/configuracao.md).

- **Na ativação do app**, o passo de reparo de instalação `Migration\ProvisionServiceAccount` (declarado em `<repair-steps><install>` de `appinfo/info.xml`) chama `AppSetup::provisionOnInstall()`: cria e protege a conta de serviço **nova**. Não faz nada se a criação automática foi desligada, se a conta já existe ou se o administrador escolheu outro uid. Nunca derruba a instalação: em caso de falha, só devolve um aviso para o terminal e registra no log.
- **Depois da ativação**, `Service\AppSetup::status()` calcula a situação de cada item (`ok`, `todo`, `attention`, `info`): conta de serviço, quem cria obras e retenção de lixeira e versões. `provisionAccount()`, `setCreators()` e `applyRetention()` são as ações; todas gravam na auditoria (`setup.*`). Uma conta que **já existe** e não foi criada pelo app só é protegida com a confirmação explícita (`adopt`), porque a proteção remove a senha e bloqueia o login.
- **Superfícies:** `Controller\SetupController` (`/api/v1/setup…`, só administradores do Nextcloud, confirmação de senha nas ações; ver [`api.md`](api.md)), a tela `src/views/AdminSetup.vue` (Administração › CDE BIM, montada por `Settings\Admin` e `src/admin.ts`) e a faixa de aviso da página do app (`setupPending` em `PageController`) e o comando `occ bimcde:setup`. Os setup checks do Nextcloud (`ISetupCheck`) mostram o mesmo estado em Administração › Visão geral.

## Fase 7: desempenho, segurança e atualização

| Tema (etapa) | Documento | Código e testes |
|---|---|---|
| Desempenho e robustez (7.1) | [`test-reports/7.1.md`](test-reports/7.1.md) | `dev/tools/load-synthetic.sh` (massa sintética reversível), `tests/Server/Api/PerformanceTest.php` (orçamento de 500 ms sobre a linha de base); `EXPLAIN` das consultas principais: nenhum índice novo foi necessário |
| Segurança (7.2) | [`security.md`](security.md), [`research/review-7.2.md`](research/review-7.2.md), [`test-reports/7.2.md`](test-reports/7.2.md) | `tests/Unit/Security/RouteSecurityTest.php` (reflexão sobre as rotas: nada público, `NoCSRFRequired` só em GET revisados, limites de taxa), `tests/Server/Api/CrossProjectAccessTest.php` (IDOR em todas as rotas por obra ou arquivo), `PasswordConfirmationRequired` no `SetupController` |
| Atualização e compatibilidade (7.3) | [`compatibility.md`](compatibility.md), [`test-reports/7.3.md`](test-reports/7.3.md) | `dev/tools/test-upgrade.sh`, `.github/workflows/upgrade.yml` (matriz v0.2–v0.5), `nc_version` nos workflows Integration e Upgrade |

**Regra que a fase 7 consolidou:** a autorização vem **antes** de qualquer validação do pedido (arquivo, parâmetros); assim quem não participa da obra recebe sempre a mesma resposta, exista a obra ou não. O `RouteSecurityTest` e o `CrossProjectAccessTest` impedem que uma rota nova fuja disso sem que o CI falhe.
