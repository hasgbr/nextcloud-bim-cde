# LESSONS — lições aprendidas

Formato de cada entrada:

```
## [n.m] Título curto — AAAA-MM-DD
Contexto: … | Problema: … | Causa raiz: … | Solução: … | Como evitar: … | Arquivos: …
```

## Lições pré-registradas (do plano)
1. **Container efêmero:** commit e push frequentes. A instância NC é recriável por script; os dados de dev são descartáveis.
2. **`occ` sempre como `www-data`** (`dev/occ`). Rodar como root cria arquivos com dono errado e quebra o NC.
3. **Strings traduzíveis** precisam ser literais em `t()`. Concatenar ou usar variável quebra a extração.
4. **Migrations são imutáveis** depois de mergeadas; sempre criar uma nova.
5. **CSP do NC** bloqueia WASM e workers `blob:` por padrão. Usar `AddContentSecurityPolicyEvent` apenas nas páginas do app.
6. **API privada (`OC\…`)** só no wrapper de storage, isolada em `lib/Storage/`, com testes de matriz. Nada de `OC\` no resto do código; o Psalm deve acusar.
7. **Nunca mover ou apagar** arquivos do usuário em migrações ou transições: copiar, verificar o checksum e só então registrar.
8. **Não confiar no cliente:** `fileId` e caminho sempre resolvidos via `getUserFolder($uid)`.
9. **Testes de permissão** sempre pelos 3 canais (UI, WebDAV, cliente de sync). O comportamento difere.
10. **Normas ABNT/ISO** são licenciadas: nunca commitar PDF ou texto literal; só paráfrase com número da cláusula.
11. **Repositório público:** dados fictícios sempre; nunca colar logs da produção, prints com nomes reais ou e-mails pessoais. Na dúvida, não commitar e perguntar.
12. **Fluxo de revisão:** sempre revisar e aprovar o conteúdo **congelado** (staging), nunca o arquivo vivo do WIP.
13. **Conta de serviço** é infraestrutura crítica: nunca usá-la para login interativo nem excluí-la; todo teste destrutivo é feito numa instância descartável (`dev/reset.sh`).

---


## Lições registradas durante a execução

## [0.1] Binários baixados não podem ser instalados no sistema sem aprovação — 2026-12-04
Contexto: instalar o gitleaks em /usr/local/bin para o hook de pre-commit. | Problema: a instalação do binário baixado foi bloqueada pela política de permissões da sessão. | Causa raiz: instalar executáveis baixados fora do projeto exige aprovação explícita do usuário. | Solução: o hook roda o gitleaks só se ele estiver no PATH (senão avisa) e o CI roda o gitleaks de forma obrigatória. | Como evitar: pedir a aprovação do usuário antes de instalar ferramentas de sistema; preferir ferramentas executadas no CI. | Arquivos: dev/hooks/pre-commit, .github/workflows/privacy.yml

## [0.2] Instalação de sistema bloqueada pela política da sessão — 2026-12-04
Contexto: rodar `dev/setup-nextcloud.sh` (apt-get, Apache, PostgreSQL, download do Nextcloud). | Problema: a execução foi negada pelo classificador de permissões da sessão (modo automático). | Causa raiz: ações que instalam software no sistema e sobem serviços exigem aprovação explícita do usuário. | Solução: scripts versionados e documentados, e pedido de autorização ao usuário (regra de permissão ou execução manual). | Como evitar: em ambientes novos, pedir a autorização **antes** de etapas de infraestrutura; considerar salvar o script como setup script do ambiente cloud. | Arquivos: dev/setup-nextcloud.sh, dev/start.sh

## [0.2] `occ config:system:set` em arrays aninhados quebra a instância — 2026-12-04
Contexto: configurar `apps_paths` com `occ config:system:set apps_paths 0 path …`. | Problema: após a 1ª chave, o NC ficou sem `url`/`writable` e passou a responder "apps directory not found" (HTTP 503); comandos seguintes falharam. | Causa raiz: cada `set` grava a config parcial imediatamente, e o NC valida `apps_paths` a cada carga. | Solução: escrever `config/apps.config.php` completo (o NC mescla `*.config.php`). | Como evitar: configurações estruturadas do NC sempre via arquivo `*.config.php`. | Arquivos: dev/setup-nextcloud.sh

## [0.2] Proxy da sessão bloqueia downloads de releases do GitHub — 2026-12-04
Contexto: baixar o Mailpit e o gitleaks de `github.com/<org>/<repo>/releases`. | Problema: HTTP 403 do proxy para repositórios não anexados à sessão. | Causa raiz: política de rede do ambiente cloud. | Solução: alternativas sem download (smtp-sink em Python puro) e ferramentas executadas no CI (gitleaks). | Como evitar: preferir pacotes apt/npm/composer (permitidos) ou código próprio; não depender de binários de releases do GitHub no ambiente de dev. | Arquivos: dev/start.sh, dev/tools/smtp-sink.py

## [0.2] Nextcloud 35 exige PHP 8.3–8.5 — 2026-12-04
Contexto: o plano previa PHP ≥ 8.2. | Problema: o NC 35 recusa PHP < 8.3 e marca o 8.3 como obsoleto. | Solução: o app declara `php min-version 8.3 / max-version 8.5`; recomendar 8.4 em produção. | Como evitar: checar `lib/versioncheck.php` da versão alvo antes de fixar dependências. | Arquivos: docs/PLANO.md

## [0.4] Ler o código da versão exata evita decisões erradas no plano — 2026-12-04
Contexto: pesquisa de APIs do NC 35.0.3 antes do scaffold. | Problema: várias suposições do plano estavam imprecisas: o `Wrapper` base repassa `copyFromStorage`/`moveFromStorage`/`writeStream` sem checagem; a CSP global afetaria todas as páginas; não há coluna em views nativas do Files; a aba da sidebar é Web Component; desativar o dono pode esconder os shares (`hide_disabled_user_shares`, com padrões inconsistentes). | Causa raiz: as APIs mudam entre majors e a documentação pública fica atrás do código. | Solução: `docs/research/*.md` com arquivo e linha de cada API e plano atualizado. | Como evitar: antes de cada etapa que toca uma API do NC, conferir o arquivo citado na pesquisa (as linhas mudam em patches) e reabrir a pesquisa a cada nova major. | Arquivos: docs/research/, docs/PLANO.md

## [0.4] Redis iniciado do diretório do repo grava `dump.rdb` nele — 2026-12-04
Contexto: `redis-server --daemonize yes` chamado pelos scripts de dev. | Problema: o snapshot `dump.rdb` apareceu no repositório. | Causa raiz: sem `--dir`, o Redis usa o diretório de trabalho do processo. | Solução: `--dir /var/lib/redis` nos scripts e `dump.rdb` no `.gitignore`. | Como evitar: todo daemon iniciado por script recebe um diretório de dados explícito. | Arquivos: dev/start.sh, dev/setup-nextcloud.sh, .gitignore

## [0.3] IfcOpenShell: configurações globais e relógio quebram o determinismo — 2026-12-04
Contexto: gerar fixtures IFC reproduzíveis com `ifcopenshell.api`. | Problema: (1) depois do modelo IFC2X3, o modelo seguinte saía com OwnerHistory que apontava para entidades de outro arquivo (144 erros de validação); (2) os bytes mudavam a cada execução. | Causa raiz: `ifcopenshell.api.owner.settings.get_user/get_application` são globais do processo; `create_owner_history` usa `time.time()`, e o pacote reexporta a função com o mesmo nome do módulo (o `import … as` pega a função, não o módulo). | Solução: redefinir os settings a cada modelo; fixar o tempo patchando os módulos via `sys.modules[...]`; GlobalIds com RNG semeado. | Como evitar: gerar 2× e comparar sha256 + `ifcopenshell.validate` sempre que mexer no gerador. | Arquivos: dev/tools/gen-fixtures.py

## [0.3] Proxy da sessão não permite apagar branches remotas — 2026-12-04
Contexto: limpar as branches das etapas depois do merge dos PRs. | Problema: `DELETE git/refs` e `git push --delete` retornam 403 do proxy (só merges e criação de PRs são permitidos). | Solução: manter as branches; o usuário pode apagá-las na UI do GitHub ou ativar "Automatically delete head branches" nas configurações do repositório. | Como evitar: não tentar apagar branches desta sessão; registrar no relatório. | Arquivos: —

## [0.5] npm 10 quebra com as peers do jsdom/vitest; usar npm 11 — 2026-12-04
Contexto: `npm install` do frontend (vitest 4 + jsdom 30 + @nextcloud/eslint-config 9). | Problema: `Cannot read properties of null (reading 'edgesOut')` no arborist do npm 10.9. | Causa raiz: bug do npm 10 ao montar o *peer set* (jsdom → `@napi-rs/canvas`, peers com alias `@typescript/native`). | Solução: npm 11 (`npx -y npm@11 …`), a mesma versão do servidor NC 35 (`engines.npm ^11.3.0`). Também foi preciso declarar `vue-eslint-parser` explicitamente (peer não instalado). | Como evitar: usar a versão de npm do `package.json` do servidor-alvo; `Makefile` usa `NPM ?= npx -y npm@11`. | Arquivos: package.json, Makefile

## [0.5] Detalhes do scaffold no NC 35 — 2026-12-04
Contexto: primeiro app instalável. | Problemas: (1) o `info.xsd` não aceita `lang="pt_BR"` (o código é `pt-br`); (2) o JS gerado pelo `@nextcloud/vite-config` não carrega o CSS; (3) `curl` sem sessão recebe 401, não redirecionamento. | Solução: (1) `lang="pt-br"` no info.xml (as traduções de `l10n/` continuam `pt_BR`); (2) `Util::addStyle()` junto de cada `Util::addScript()`; (3) testar o redirecionamento ao login com o navegador (Playwright). | Como evitar: validar o info.xml com `xmllint --schema resources/app-info.xsd`; conferir no navegador se o CSS foi aplicado. | Arquivos: appinfo/info.xml, lib/Controller/PageController.php, tests/e2e/smoke.spec.ts

## [0.6] Psalm 6 recusa o PHP 8.3 do Ubuntu 24.04 — 2026-12-04
Contexto: rodar o Psalm localmente. | Problema: "Psalm requires a PHP version >= 8.3.16. You are running 8.3.6", sem opção de contornar. | Causa raiz: o Psalm compara a versão nominal; o Ubuntu mantém "8.3.6" e faz backport das correções. | Solução: o Psalm roda no CI (`setup-php`); `dev/tools/psalm.sh` pula localmente com aviso (ou usa `PSALM_PHP`). Baixar um PHP avulso foi negado pela política da sessão. | Como evitar: ferramentas com exigência rígida de versão de runtime rodam no CI; não instalar runtimes paralelos na VM sem autorização. | Arquivos: dev/tools/psalm.sh, .github/workflows/lint.yml

## [0.6] Stubs `nextcloud/ocp` não têm autoload — 2026-12-04
Contexto: testes unitários sem o servidor. | Problema: `Class "OCP\AppFramework\App" not found`. | Causa raiz: o pacote `nextcloud/ocp` só traz os arquivos, sem a seção `autoload`. | Solução: `autoload-dev` PSR-4 `OCP\\` → `vendor/nextcloud/ocp/OCP/`. | Como evitar: em testes unitários, mockar interfaces OCP e nunca depender de `OC\`. | Arquivos: composer.json

## [0.7] Regex de "argumento não literal" com `\s*` + lookahead negativo dá falso positivo — 2026-12-04
Contexto: detectar `t('bimcde', variavel)`. | Problema: `,\s*(?!['"])` casava `t('bimcde', 'texto')`, porque o `\s*` volta atrás para zero espaços e o lookahead vê o espaço. | Solução: incluir o espaço no lookahead: `,\s*(?![\s'"`])`. | Como evitar: testar todo detector com casos positivos **e** negativos (cópia descartável do repo). | Arquivos: dev/tools/l10n.py

## [0.8] Workflows só com `pull_request` não rodam no push da branch — 2026-12-04
Contexto: esperar o CI logo após o push. | Problema: só o Privacy (que tem `push`) rodou; o loop de espera esgotou o tempo. | Causa raiz: Lint, Unit e Integration disparam em `pull_request` e em push na `main`, não em push de branch. | Solução: abrir o PR **antes** de esperar o CI. | Como evitar: no fluxo da etapa, a ordem é push → PR → esperar. | Arquivos: .github/workflows/*.yml

## [0.8] Bibliotecas do viewer buscam worker e WASM no unpkg por padrão — 2026-12-04
Contexto: leitura dos `.d.ts`/`.mjs` da That Open 3.6. | Problema: `FragmentsManager.getWorker()` e `IfcLoader.setup()` (com `autoSetWasm`, ligado por padrão) baixam arquivos de `unpkg.com`. | Solução: servir de `js/vendor/` (`@thatopen/fragments/worker` e `web-ifc.wasm`) e usar `autoSetWasm: false`. | Como evitar: o e2e do viewer falha se houver requisição para outra origem. | Arquivos: docs/research/thatopen.md

## [0.9] ForbiddenException dentro do rename via DAV vira 500 — 2026-12-04
Contexto: spike da máscara. | Problema: MOVE da pasta `ELE` (mesma pasta-pai) respondeu 500. | Causa raiz: `Node::setName` não converte `ForbiddenException` em 403; o DAV anunciava `N`/`V` porque a pasta tinha UPDATE. | Solução: manter as permissões exibidas coerentes com as regras (pasta estrutural sem UPDATE), para a camada DAV recusar com 403 antes. | Como evitar: a máscara precisa ser coerente em `getPermissions`, `getMetaData`, `getCache` e `getDirectoryContent`; o wrapper é só a segunda linha. | Arquivos: lib/Storage/ (1.6)

## [0.9] AppConfig tem cache local de 3 s por processo — 2026-12-04
Contexto: medir o efeito de `occ config:app:set` e `app:disable` no Apache. | Problema: a primeira leitura depois da mudança devolvia o estado antigo. | Causa raiz: `LOCAL_CACHE_TTL = 3` em `lib/private/AppConfig.php`. | Solução: esperar 4 s nos scripts de teste; na 1.6, regras em tabela própria com cache distribuído e invalidação. | Arquivos: dev/tools/spike-mask.sh (branch spike/mask)

## [0.9] Desativar a conta dona esconde todas as obras — 2026-12-04
Contexto: teste 19 do spike. | Problema: com `cde` desativada, os membros recebem 404 nas obras. | Causa raiz: `files_sharing hide_disabled_user_shares` (ausente ou `yes`). | Solução: na 1.9, manter `cde` ativa com login bloqueado (recomendado no ADR-001). | Como evitar: nunca usar `user:disable` na conta de serviço. | Arquivos: docs/research/nc35-sharing.md

## [0.9] firstrunwizard quebra o e2e — 2026-12-04
Contexto: e2e com usuário que nunca abriu o Files. | Problema: o modal "Nextcloud Hub" intercepta os cliques. | Solução: `dev/setup-nextcloud.sh` desativa o `firstrunwizard`. | Arquivos: dev/setup-nextcloud.sh

## [1.1] Entity ignora setter com valor igual ao inicial → campo fora do INSERT — 2026-12-05
Contexto: mappers da 1.1. | Problema: NOT NULL violation em `principal_type`. | Causa raiz: `Entity::setter` retorna sem `markFieldUpdated` quando o valor é igual ao atual; com a propriedade iniciada em `'user'`, `setPrincipalType('user')` não marca nada, e o `QBMapper::insert` só grava os campos marcados. | Solução: o construtor de cada entidade marca os campos com valor inicial não nulo (o `fromRow` zera a marcação). | Como evitar: `EntityDefaultsTest` cobre todas as entidades; ao criar uma entidade nova, inclua-a lá. | Arquivos: lib/Db/*.php

## [1.2] pcov mede 0% quando o projeto tem `src/` — 2026-12-05
Contexto: cobertura da 1.2. | Problema: relatório com 0% em todas as classes, apesar dos testes passarem. | Causa raiz: sem `pcov.directory`, o pcov escolhe sozinho `src/` (aqui, o front Vue) e ignora `lib/`. | Solução: `php -d pcov.directory=lib vendor/bin/phpunit …` no script `test:coverage`. | Como evitar: usar sempre o script do composer, local e no CI. | Arquivos: composer.json, dev/tools/coverage-check.py

## [1.2] `IGroupManager::getUserGroupIds` exige `IUser` — 2026-12-05
Contexto: `ProjectAccessService`. | Problema: o primeiro rascunho passava um objeto qualquer com o uid. | Solução: buscar o usuário com `IUserManager::get()` (usuário inexistente → sem grupos) e converter os ids para string (grupos numéricos chegam como int). | Como evitar: conferir a assinatura no `vendor/nextcloud/ocp` antes de usar uma interface. | Arquivos: lib/Service/ProjectAccessService.php

## [1.3] NC 35 barra share de grupo de quem não é membro do grupo — 2026-12-05
Contexto: criar os shares da obra com `shareapi_only_share_with_group_members=yes`. | Problema: "Sharing is only allowed within your own groups". | Causa raiz: no NC 35, `Share20\Manager::generalChecks` dispara `RestrictInteractionEvent`, e o `core/Listener/RestrictInteractionListener` exige que o dono e o `sharedBy` participem do grupo destinatário (a pesquisa 0.4 olhou só o `DefaultShareProvider`). | Solução: a conta de serviço é membro de todos os grupos gerenciados (ADR-003); ela não recebe montagem porque o files_sharing ignora shares de que o usuário é dono. | Como evitar: testar com as opções de restrição do admin ligadas (o teste server cobre). | Arquivos: lib/Service/ProjectService.php, GroupSyncService.php

## [1.3] Entrar num grupo depois do share ignora o alvo da montagem — 2026-12-05
Contexto: membro adicionado à obra depois da criação. | Problema: as montagens apareciam como `/ELE` e `/Obra (2)` em vez de `/CDE/<CÓDIGO> – …`. | Causa raiz: o aceite automático (`UserAddedToGroupListener` → `DefaultShareProvider::createUserSpecificGroupShare`) grava o sub-share com `<share_folder>/<nome da pasta>`. | Solução: depois de `addUser`, criar `/CDE` na home do membro e chamar `IShareManager::moveShare()` para cada share do grupo. | Como evitar: conferir a montagem pelo WebDAV como o destinatário, não só o `file_target` do share de grupo. | Arquivos: lib/Service/GroupSyncService.php

## [1.3] `IGroup::getUsers()` desatualizado dentro de UserAdded/UserRemovedEvent — 2026-12-05
Contexto: ressincronizar quando muda um grupo que participa de uma obra. | Problema: quem saiu do grupo continuava no grupo da equipe. | Causa raiz: `OC\Group\Group::removeUser` dispara o evento **antes** de atualizar a lista em cache do objeto. | Solução: ler a composição do backend com `searchUsers('')`. | Arquivos: lib/Service/GroupSyncService.php

## [1.4] Montagens do usuário ficam em cache no processo — 2026-12-05
Contexto: teste do repair no mesmo processo que adicionou os membros. | Problema: `getUserFolder('arq1')->get('CDE/<C> – …')` dava NotFound, apesar de o WebDAV mostrar a pasta. | Causa raiz: o `placeMounts` inicializa o sistema de arquivos do membro antes do `moveShare`; as montagens ficam em cache até o fim do processo. | Solução: conferir o que o membro vê (e mover pastas como ele) pelo WebDAV, em outro processo. | Como evitar: nos testes server, usar a API de arquivos só para a conta de serviço; para membros, WebDAV. | Arquivos: tests/Server/Command/CommandsTest.php

## [1.4] Share recriado aparece como `/<pasta>` para quem já está no grupo — 2026-12-05
Contexto: `bimcde:repair` recriando um share apagado. | Problema: os membros viam a raiz da obra em `/Obra` em vez de `/CDE/<C> – CDE`. | Causa raiz: mesmo achado 2 do ADR-003, agora na criação do share (e não na entrada no grupo): o NC grava o sub-share de cada membro com o nome da pasta. | Solução: `GroupSyncService::placeShareForGroup()` logo depois de criar o share. | Como evitar: todo código que cria share de grupo com membros já existentes precisa posicionar as montagens. | Arquivos: lib/Service/RepairService.php, GroupSyncService.php

## [1.4] `TestCase::run()` é final no PHPUnit 11 — 2026-12-05
Contexto: helper `run()` para o CommandTester. | Problema: erro fatal "Cannot override final method". | Solução: helper com outro nome (`exec`). | Arquivos: tests/Server/Command/CommandsTest.php

## [1.4] Nome de pasta numérico vira chave inteira em array PHP — 2026-12-05
Contexto: mapa pasta → equipe da importação de obra legada. | Problema (prevenido): uma pasta chamada `2024` vira a chave `int(2024)` no array, e `Folder::get(2024)` falha com `strict_types`. | Solução: `(string)` nas chaves antes de usá-las como caminho. | Como evitar: em mapas indexados por nome de pasta ou arquivo, sempre converter a chave. | Arquivos: lib/Service/LegacyService.php, ProjectService.php

## [1.5] Simulador de acesso pode revelar o que o usuário não vê — 2026-12-05
Contexto: rota `/access` para o participante simular o próprio acesso. | Problema (prevenido): o `explain()` informa `exists` olhando a pasta da obra como a conta de serviço; um membro comum descobriria nomes de arquivos no WIP de outra equipe (ISO-05). | Solução: para quem não é `admin` da obra, `exists`/`isDir` só são verdadeiros se o próprio usuário enxerga o item. | Como evitar: toda rota que consulta arquivos como a conta de serviço precisa filtrar o resultado pelo que o usuário que pediu enxerga. | Arquivos: lib/Controller/ProjectApiController.php

## [1.5] Psalm e os genéricos de `DataResponse` — 2026-12-05
Contexto: rotas OCS com `@return DataResponse<status, tipo, array{}>` para o openapi-extractor. | Problema: 23 erros do Psalm no CI (InvalidReturnType). | Causa raiz: (1) `new DataResponse($x)` sem status explícito é inferido como "qualquer status"; (2) um helper que devolve `DataResponse` sem genéricos apaga o tipo; (3) o helper de erro devolve 5 status, e cada rota precisa declarar todos. | Solução: status sempre explícito (`Http::STATUS_OK`), `guard()` com `@template S of Http::STATUS_*`/`@template T`, headers `[]` explícitos, e todas as rotas com a mesma união de erros (400/403/404/409/500), cada uma com descrição. | Como evitar: rodar o Psalm antes do push. Localmente o PHP 8.3.6 é recusado só pela versão nominal; dá para rodar relaxando temporariamente a checagem em `vendor/vimeo/psalm/src/Psalm/Internal/CliUtils.php` (8_03_16 → 8_03_00) e restaurando em seguida. O `vendor/` não é versionado. | Arquivos: lib/Controller/ProjectApiController.php

## [1.6] PUT do WebDAV renomeia um arquivo parcial — 2026-12-05
Contexto: regra `rwc` (sem excluir) numa pasta mascarada. | Problema: o PUT continuava 403. | Causa raiz: o DAV grava `<nome>.ocTransferId<n>.part` e renomeia para o nome final; o `rename()` do wrapper exigia alterar e excluir na origem. | Solução: como no `PermissionsMask` do core, renomear o `.part` para a mesma pasta exige só a escrita do destino, e apagar um `.part` exige só criar na pasta. | Como evitar: testar regras sem `d` pelo WebDAV, não só pela API de arquivos. | Arquivos: lib/Storage/PermissionMaskWrapper.php

## [1.6] Montagem de share recém-criado não aparece por caminho no mesmo processo — 2026-12-05
Contexto: sonda direta no storage em teste server. | Problema: `getUserFolder('ele1')->get(<montagem>)` dava NotFound, mesmo com `\OC_Util::tearDownFS()`. | Causa raiz: por caminho, o NC monta só o que já está na tabela de montagens do usuário (`oc_mounts`), que ainda não conhecia o share criado no teste. | Solução: `getFirstNodeById(<fileid da obra>)` força a montagem completa. | Como evitar: em testes server, chegar às montagens de outro usuário pelo fileid. | Arquivos: tests/Server/Storage/MaskTest.php

## [1.6] Cache entre requisições na máscara é *fail-open* — 2026-12-05
Contexto: o plano previa um cache distribuído das ligações share ↔ obra. | Problema (prevenido): o APCu do `occ` é separado do APCu do Apache, então uma regra alterada pelo `occ` não invalidaria o cache do servidor web; e cada janela de cache desatualizado deixa quem saiu da obra continuar escrevendo. | Solução: ler obras, regras e participações do banco a cada requisição, preguiçosamente; o custo medido ficou no ruído (#17). | Como evitar: em código de permissão, medir antes de pôr cache; se precisar, usar um cache que o CLI também invalide (Redis) e TTL curto. | Arquivos: lib/Storage/ProjectMountResolver.php

## [1.6] Psalm e classes privadas do Nextcloud — 2026-12-05
Contexto: `lib/Storage/` estende `OC\Files\Storage\Wrapper\Wrapper` e `CacheWrapper`, que não estão no `nextcloud/ocp`. | Problema: UndefinedClass/MissingDependency no Psalm. | Solução: `dev/tools/gen-psalm-stubs.py` gera stubs a partir do código do NC instalado (`tests/stubs/oc-private.php`, em `<stubs>` do `psalm.xml`). | Como evitar: regenerar os stubs a cada versão major do NC, junto com a matriz da máscara. | Arquivos: dev/tools/gen-psalm-stubs.py, psalm.xml

## [1.7] Região rolável sem foco por teclado — 2026-12-05
Contexto: axe-core na aba Permissões, com a matriz em área com rolagem. | Problema: o axe apontou a região sem foco por teclado: quem só usa teclado não consegue rolar a matriz. | Causa raiz: a `div` com `overflow` não é focável por padrão, e não tem papel nem rótulo para leitores de tela. | Solução: `tabindex="0"`, `role="region"` e `aria-label` na região. | Como evitar: toda área com rolagem precisa de foco por teclado e de rótulo; rodar o axe nas telas com tabelas largas. | Arquivos: src/views/PermissionsTab.vue

## [1.7] vue-router no vitest: mock sem importOriginal quebra o componente — 2026-12-05
Contexto: teste do assistente de obra que mocka o `vue-router` para não depender de rotas reais. | Problema: o componente falhava ao renderizar (falta `routerKey`) mesmo com o mock. | Causa raiz: `vi.mock` sem `importOriginal` substitui o módulo inteiro, e o `routerKey` (usado pelo próprio `vue-router`) deixa de existir. | Solução: `vi.mock('vue-router', async (importOriginal) => ({ ...(await importOriginal()), useRouter: … }))`, mantendo só o que o teste precisa trocar. | Como evitar: ao mockar um módulo de biblioteca, partir sempre do original e sobrescrever só as funções usadas. | Arquivos: src/views/ProjectWizard.spec.ts

## [1.7] `occ config:app:set --type=array` exige JSON em --value — 2026-12-05
Contexto: configuração `project_creators` (lista de grupos que podem criar obras). | Problema: gravar a lista com `--type=array` e um valor simples (uma lista separada por vírgulas) não gravava a lista esperada. | Causa raiz: com `--type=array`, o `occ` lê o `--value` como JSON; sem colchetes e aspas, o valor não vira lista. | Solução: `occ config:app:set bimcde project_creators --type=array --value='["grupo-criadores"]'`; conferir com `occ config:app:get`. | Como evitar: nos exemplos de comando, sempre mostrar o valor em JSON e incluir o passo de conferência. | Arquivos: docs/admin-guide/pt_BR/configuracao.md, docs/admin-guide/en/configuration.md

## [1.8] `beforeEach` com `mockReset()` sem chaves quebra o teste seguinte — 2026-12-05
Contexto: testes Vitest da aba CDE, com mocks reiniciados antes de cada teste. | Problema: o teste seguinte falhava por causa do anterior. | Causa raiz: `beforeEach(() => mock.mockReset())` com arrow function sem chaves devolve o mock; o vitest trata o valor devolvido como função de teardown e a executa depois do teste. | Solução: usar chaves: `beforeEach(() => { mock.mockReset(); })`. | Como evitar: em hooks (`beforeEach`, `afterEach`), sempre usar bloco com chaves quando a função não deve devolver nada. | Arquivos: src/files/SidebarTab.spec.ts

## [1.8] Nextcloud 35 não abre a barra lateral por `opendetails=true` — 2026-12-05
Contexto: e2e que precisa da aba CDE aberta sobre um arquivo. | Problema: o parâmetro de URL `opendetails=true` não abria a barra lateral. | Causa raiz: no NC 35 (observado no navegador; não investigado no código do app Files), esse parâmetro não abre a barra lateral. Além disso, a grade e a lista têm elementos duplicados com o mesmo texto do nome do arquivo. | Solução: os testes esperam `networkidle`, abrem "Detalhes" (em en, "Details") pelo menu da linha e localizam a linha por `tr[data-cy-files-list-row-name="<nome>"]`. | Como evitar: não depender de parâmetros de URL do app Files; usar o menu da linha e seletores `data-cy-*`. | Arquivos: tests/e2e/files-sidebar.spec.ts

## [1.8] Aba da barra lateral exige Web Component; criá-lo à mão preserva o CSS — 2026-12-05
Contexto: o Files do NC 35 só aceita aba de barra lateral como Web Component (`registerSidebarTab` com `tagName`). | Problema: montar a aba com `defineCustomElement` do Vue exigiria shadow DOM, e o CSS global do Nextcloud não chegaria à aba. | Causa raiz: o shadow DOM isola o estilo da página. | Solução: definir o Custom Element à mão, sem shadow DOM, e montar um app Vue dentro dele; a aba herda o CSS global. | Como evitar: em abas e componentes injetados no Nextcloud, preferir Custom Element simples sem shadow DOM, a menos que haja motivo para isolar o estilo. | Arquivos: src/files/element.ts, src/files.ts

## [1.9] `BeforeShareCreatedEvent` não serve para veto com mensagem — 2026-12-05
Contexto: bloquear links públicos e e-mail numa obra sensível, com uma mensagem que o usuário entenda. | Problema: o listener lançava exceção e o compartilhamento era criado mesmo assim; com `setError()`, a mensagem chegava só como "Failed to create share.". | Causa raiz: o Manager do Nextcloud captura as exceções de listeners desse evento e só as registra em log; `setError()` vira exceção genérica no controller. | Solução: `RestrictInteractionEvent` com `InteractionRestrictedException` (NC 34.0.2+), cuja mensagem traduzida chega ao usuário com 403. | Como evitar: antes de usar um evento para veto, conferir na pesquisa (`docs/research/`) se a exceção é propagada até o usuário, com a linha do código. | Arquivos: lib/Listener/SensitiveShareListener.php, docs/research/nc35-security-1.9.md

## [1.9] Cache de configuração do app atrasa teste via HTTP — 2026-12-05
Contexto: teste que muda `protected_accounts` pela CLI e depois faz login pelo servidor web. | Problema: a mudança feita pelo `occ` não valia para o Apache logo em seguida, e o resultado do teste dependia do tempo. | Causa raiz: o AppConfig do Nextcloud guarda a configuração do app em cache local por 3 s, e o `occ` não invalida o cache do processo do servidor web. | Solução: esperar 4 s depois da mudança, antes da requisição HTTP. | Como evitar: em código de segurança, não supor que uma configuração gravada agora vale na requisição seguinte; em testes HTTP, esperar a janela do cache. | Arquivos: tests/Server/ProtectedAccountTest.php, lib/Service/ProtectedAccounts.php

## [1.9] Reparo automático de grupo muda o teste que simula dano — 2026-12-05
Contexto: teste do reparo que apaga um grupo gerenciado junto com outros danos (share, permissão, membro, pasta). | Problema: o grupo voltava antes dos outros danos, e a suíte server teve 1 falha. | Causa raiz: o `ProjectLifecycleListener` recria grupos `bimcde-*` excluídos fora do app assim que a exclusão acontece, então o estado simulado pelo teste deixou de ser o esperado. | Solução: apagar o grupo gerenciado antes dos demais danos, e reexecutar a suíte (CommandsTest 4 OK). | Como evitar: ao adicionar um reparo automático, revisar os testes que simulam dano e fazer a simulação na ordem em que ela aconteceria de fato. | Arquivos: lib/Listener/ProjectLifecycleListener.php, tests/Server/Command/CommandsTest.php

## [1.10] Restauração da lixeira depende da sessão PHP: só no cron, como a conta dona — 2026-12-05
Contexto: restaurar, como a conta de serviço, um item que um membro excluiu no WIP. | Problema: a API de restauração do `files_trashbin` parecia aceitar o dono do item, mas não recebe o usuário como argumento. | Causa raiz: `LegacyTrashBackend::restoreItem` chama `Trashbin::restore`, que usa `OC_User::getUser()` (a sessão PHP). `setVolatileActiveUser` não basta, e `setUser` grava `user_id` na sessão do navegador do líder, o que abriria escalada de privilégio em requisições paralelas. | Solução: a restauração vira `RestoreTrashItemJob` (fila), executada pelo cron do sistema, onde a sessão é só da execução. Em AJAX ou webcron o job se reagenda sem restaurar. | Como evitar: nunca trocar o usuário da sessão numa requisição web para operar sobre arquivos de outra conta; se a operação for de outro dono, use job ou CLI. | Arquivos: lib/BackgroundJob/RestoreTrashItemJob.php, lib/Service/ProjectTrashService.php, docs/research/nc35-trash-1.10.md (§2.3)

## [1.10] `restoreItem` não informa falha: conferir o resultado no destino — 2026-12-05
Contexto: restauração de item cuja pasta pai tinha sumido. | Problema: a chamada não devolve falha, e o item podia voltar para a raiz da home da conta de serviço, fora da obra. | Causa raiz: o retorno de `Trashbin::restore` é descartado pelo `files_trashbin`. | Solução: o serviço verifica o resultado e audita `trash.restore_done` ou `trash.restore_failed`, este último com o motivo, e notifica o solicitante. | Como evitar: não tratar uma chamada a API de terceiros como sucesso sem checar o efeito. | Arquivos: lib/Service/ProjectTrashService.php, docs/research/nc35-trash-1.10.md (resumo, item 3)

## [1.10] Retenção `auto` permite apagar a lixeira a qualquer idade — 2026-12-05
Contexto: a conta dona guarda os arquivos das obras e tinha a lixeira com a retenção padrão. | Problema: o core pode apagar itens de qualquer idade para liberar espaço, então "a lixeira guarda por N dias" deixa de ser verdade. | Causa raiz: com `trashbin_retention_obligation` (e `versions_retention_obligation`) em `auto`, `isExpired` devolve verdadeiro com a cota excedida, antes de olhar a idade; `canPurgeToSaveSpace` vale em `auto`, `D, auto` e `auto, D`. | Solução: o setup check avisa quando alguma ponta é `auto`; a recomendação é `90, 365` para a lixeira e a política de versões definida com a equipe. Não definir `trashbin_size` para a conta de serviço. | Como evitar: conferir a política de retenção do core antes de documentar prazos; o aviso só é útil se o guia disser o valor recomendado. | Arquivos: lib/SetupCheck/ServiceAccountCheck.php, docs/research/nc35-trash-1.10.md (§7)

## [fase 1] Regra restritiva numa subpasta é contornada renomeando a pasta acima — 2026-12-05
Contexto: máscara de storage (obras legadas) com regras por prefixo de caminho. | Problema: quem podia renomear ou excluir uma pasta acima da regra fazia o caminho novo deixar de casar com ela. | Causa raiz: só as pastas das equipes eram tratadas como estruturais; o prefixo é o único elo entre regra e pasta. | Solução: `PathRuleResolver` marca como estruturais todos os ancestrais de regras que não concedem alterar, criar e excluir. | Como evitar: toda regra baseada em caminho precisa travar também os ancestrais; testar MOVE e DELETE do pai. | Arquivos: `lib/Service/PathRuleResolver.php`, `tests/Server/Storage/MaskTest.php`.

## [fase 1] Teste destrutivo só no CI efêmero, com guarda no próprio script — 2026-12-05
Contexto: validar a trava da exclusão da conta `cde` real. | Problema: rodar na instância de dev arriscaria os dados. | Causa raiz: a conta dona guarda todas as obras. | Solução: `dev/tools/test-cde-deletion.sh` recusa rodar sem `CI=1` ou `BIMCDE_DISPOSABLE=1` e é o último passo do job de integração. | Como evitar: todo script que destrói dados traz a guarda dentro de si, não só na documentação. | Arquivos: `dev/tools/test-cde-deletion.sh`, `.github/workflows/integration.yml`.

## [2.1] `vite-plugin-static-copy` resolve `dest` a partir da raiz do repositório — 2026-12-05
Contexto: copiar o worker de fragments e o WASM do web-ifc para `js/vendor/` no build. | Problema: com `dest: 'vendor'` os arquivos caíram em `vendor/` (a pasta do Composer), e o WASM manteve o caminho `node_modules/web-ifc/`. | Causa raiz: o `outDir` do app é a raiz do repositório, e o plugin usa `dest` relativo a ele. | Solução: `dest: 'js/vendor'` e `rename: { stripBase: true }`. | Como evitar: conferir onde os arquivos copiados caíram (`find -name`) antes de seguir. | Arquivos: `vite.config.ts`.

## [2.1] Bibliotecas que baixam recursos de CDN por padrão — 2026-12-05
Contexto: That Open (`IfcLoader` com `autoSetWasm`, `FragmentsManager.getWorker()`). | Problema: o padrão busca WASM e worker em `unpkg.com`, o que a CSP do Nextcloud bloqueia e vaza o uso a terceiros. | Causa raiz: as bibliotecas supõem hospedagem pública. | Solução: `autoSetWasm: false`, caminho local e `fragments.init(<url local>)`; o e2e falha se houver requisição a host externo. | Como evitar: todo teste de página com biblioteca de terceiros captura `page.on('request')`. | Arquivos: `src/viewer/engine/IfcEngine.ts`, `tests/e2e/viewer.spec.ts`.

## [2.1] Build do viewer estoura o heap padrão do Node no CI — 2026-12-05
Contexto: o bundle `bimcde-viewer` (three.js, That Open, web-ifc) tem 5 MB e 17 MB de source map. | Problema: o job Lint falhou com "JavaScript heap out of memory" no `npm run build` (o limite padrão do Node é ~2 GB), embora funcionasse na máquina de dev. | Causa raiz: minificação e source maps do bundle grande. | Solução: `NODE_OPTIONS=--max-old-space-size=6144` nos scripts `build` e `dev` do `package.json` (vale para CI, release e `make`). | Como evitar: depois de adicionar uma dependência pesada, rodar o build com um limite de memória baixo (`NODE_OPTIONS=--max-old-space-size=2048`) para reproduzir o CI. | Arquivos: `package.json`.

## [2.2] `ISimpleFolder::getDirectoryListing()` só lista arquivos — 2026-12-06
Contexto: cache de fragments em `IAppData` com subpastas (`shared/`, `u/<hash>/`). | Problema: o job de limpeza não encontrava nada e as entradas de arquivos excluídos nunca saíam. | Causa raiz: `SimpleFolder::getDirectoryListing()` filtra e devolve só `File`, nunca subpastas. | Solução: uma pasta só (`fragments/`) com o escopo no nome do arquivo (`s-…` e `u<hash>-…`). | Como evitar: não depender de subpastas em `IAppData`; testar a limpeza com uma entrada real, não só o caminho feliz. | Arquivos: `lib/Service/FragmentCacheService.php`.

## [2.2] `IRootFolder::getById` também encontra arquivos na lixeira — 2026-12-06
Contexto: decidir se o cache de um arquivo ainda vale. | Problema: arquivos excluídos continuavam "existindo" (em `/uid/files_trashbin/files/…`) e o cache deles não era limpo. | Causa raiz: a lixeira é um storage normal do mesmo dono e o `getById` varre todos os mounts. | Solução: considerar só caminhos `/uid/files/…`. | Como evitar: depois de `getById`, conferir o caminho antes de tratar o nó como "vivo". | Arquivos: `lib/Service/FragmentCacheService.php`.

## [2.2] O etag do Nextcloud não muda se a gravação cai no mesmo segundo — 2026-12-06
Contexto: chave do cache = `fileId` + etag. | Problema: `putContent` logo depois de criar o arquivo (mesmo mtime em segundos) manteve o etag e o cache velho seria servido. | Causa raiz: o etag do arquivo só é recalculado quando o mtime muda. | Solução: o token da versão é `etag-tamanho-mtime`. | Como evitar: nunca usar só o etag como identidade de conteúdo. | Arquivos: `lib/Service/FragmentCacheService.php`, `tests/Server/Api/FragmentApiTest.php`.

## [2.2] `newFile($name)` sem conteúdo cria um arquivo "preguiçoso" e o Nextcloud fecha o fluxo que recebe — 2026-12-06
Contexto: gravar o `.frag` em partes no `IAppData`. | Problema: `NewSimpleFile` só existe depois de gravar (`read`/`delete` antes dão `NotPermittedException`) e `putContent($stream)` fecha o fluxo; o `fclose` seguinte dava `TypeError`. | Causa raiz: comportamento do `NewSimpleFile`. | Solução: bufferizar o corpo em `php://temp` (conferindo o limite) e chamar `newFile($nome, $fluxo)` uma vez; fechar o fluxo só `if (is_resource())`. | Como evitar: ler `lib/private/Files/SimpleFS/` antes de planejar gravação em partes ou "arquivo temporário e renomear". | Arquivos: `lib/Service/FragmentCacheService.php`.

## [2.2] 404 esperado de `/fragments` aparece como erro no console — 2026-12-06
Contexto: o cliente tenta o cache antes de baixar o IFC. | Problema: o navegador registra "Failed to load resource: 404" na primeira abertura, e o teste de console falhava. | Causa raiz: o 404 de "sem cache" é o contrato (igual ao de "sem acesso"). | Solução: o e2e ignora só esse erro (`msg.location().url` com `/fragments` e status 404). | Como evitar: filtros de console em testes devem ser específicos (URL + mensagem), nunca genéricos. | Arquivos: `tests/e2e/viewer-ifc.spec.ts`.

## [2.3] `onItemSet` do fragments dispara antes de o modelo responder consultas — 2026-12-06
Contexto: montar a árvore espacial quando o modelo entra na lista. | Problema: `getSpatialStructure()` falhava com "Fragments: Model not found: <id>" e a árvore ficava vazia sem erro visível. | Causa raiz: o modelo entra na `list` antes de o worker terminar de carregá-lo. | Solução: emitir `IfcEngine.onReady` depois do `loadModel` e consultar só ali; a consulta antecipada é capturada e refeita. | Como evitar: nunca consultar propriedades/estrutura em `onItemSet`; esperar o fim do `core.load`. | Arquivos: `src/viewer/engine/IfcEngine.ts`, `src/viewer/ui/TreePanel.ts`.

## [2.3] `getItemsByVisibility(false)` não serve para desenhar o estado de ocultação — 2026-12-06
Contexto: olhos da árvore (visível, oculto, misto). | Problema: depois de "Mostrar tudo" a árvore ainda aparecia como "mista". | Causa raiz: o método devolve também itens sem geometria e fora do que está carregado, não só o que foi ocultado com `setVisible`. | Solução: `Selection.hidden` guarda os ids ocultos por modelo (e `forget` ao descarregar). | Como evitar: guardar do lado da aplicação o estado que o app muda; não reconstruí-lo da biblioteca. | Arquivos: `src/viewer/engine/tools/Selection.ts`, `src/viewer/ui/TreePanel.ts`.

## [2.3] Selecionar pela árvore não pode trocar de aba — 2026-12-06
Contexto: o painel de propriedades abria sozinho ao mudar a seleção. | Problema: clicar num pavimento na árvore levava para "Propriedades" e escondia a árvore (o e2e não achava mais os olhos). | Causa raiz: a troca de aba estava no ouvinte da seleção, que vale para qualquer origem. | Solução: só o clique no modelo abre as propriedades. | Como evitar: efeitos de navegação ficam no gesto do usuário, não no estado compartilhado. | Arquivos: `src/viewer/ui/ViewerUi.ts`.

## [2.3] Guzzle `query` substitui a query string da URL — 2026-12-06
Contexto: teste do endpoint `GET /models?project=`. | Problema: `ocs($user,'GET','…/models?project=X')` virava `?format=…` (a opção `query` substitui a da URL) e o código chegava vazio (400). | Causa raiz: comportamento do Guzzle com `query` como array. | Solução: passar os parâmetros pelo argumento `$params` do helper. | Como evitar: em `IntegrationTestCase::ocs`, GET sempre com `$params`. | Arquivos: `tests/Server/Api/ModelApiTest.php`.


## [2.4] `offsetTop` das páginas é relativo ao ancestral posicionado, não ao scroller — 2026-12-06
Contexto: rolar o PDF até uma página (`scrollTop = wrap.offsetTop`). | Problema: ao abrir, a primeira página aparecia rolada ~150 px além do topo (a altura da barra de ferramentas). | Causa raiz: sem `position: relative` no contêiner de rolagem, `offsetTop` conta a partir de `#bimcde-viewer`, que inclui a barra acima. | Solução: `position: relative` no scroller. | Como evitar: ao usar `offsetTop` para rolar, garantir que o contêiner de rolagem seja o `offsetParent`. | Arquivos: `src/viewer/viewer.scss`, `src/viewer/pdf/PdfViewer.ts`.

## [2.4] `destroy()` do pdf.js está na tarefa de carga, não no documento — 2026-12-06
Contexto: liberar o worker do pdf.js ao sair da página. | Problema: `PDFDocumentProxy.destroy` não existe na v6 (erro de tipo). | Causa raiz: o método fica em `PDFDocumentLoadingTask`. | Solução: guardar as tarefas de `getDocument()` e destruí-las em `dispose()`. | Como evitar: ler o `.d.ts` antes de assumir a API. | Arquivos: `src/viewer/pdf/PdfViewer.ts`.

## [2.4] Teste que passa isolado e falha na suíte completa: estado de montagem do processo — 2026-12-06
Contexto: suíte completa do servidor (≈7 min). | Problema: `CommandsTest::testAccessCheckMatchesNextcloud` falhou (máscara 0 vs 15) só na corrida completa. Primeiro atribuído a interferência de e2e/Apache em paralelo (diagnóstico errado, repetido na 2.3); a falha era determinística. | Causa raiz: testes anteriores no mesmo processo PHP (`purgeStale`, que resolve arquivos por todas as montagens) deixam o sistema de arquivos de um usuário montado sem os shares da obra criada depois; em produção cada requisição monta tudo do zero. | Solução: `\OC_Util::tearDownFS()` antes da verificação; `IMountManager::clear()` foi tentado e quebrou 8 testes. | Como evitar: ao ver "passa isolado, falha na suíte", reproduzir com `--filter` combinando o teste suspeito e os que rodam antes, em vez de culpar concorrência; testes que criam share depois de outros devem reiniciar o FS. | Arquivos: `tests/Server/Command/CommandsTest.php`.

## [2.5] `instanceof ISharedStorage` falha quando o storage do arquivo está embrulhado — 2026-12-06
Contexto: revisão N3 da fase 2: a rota de conteúdo deve recusar compartilhamentos "somente visualização" (download desligado). | Problema: `canDownload()` sempre devolvia verdadeiro; um destinatário sem permissão de download baixava o `.ifc` por `/content` e `/fragments`. | Causa raiz: o storage do nó vem embrulhado (`OCA\Files_Trashbin\Storage`, versões…): `instanceOfStorage(ISharedStorage::class)` é verdadeiro, mas `$storage instanceof ISharedStorage` é falso, e o código tratava isso como "não é compartilhamento". | Solução: desembrulhar com `getInstanceOfStorage(ISharedStorage::class)` (como já fazia `FileSystemSetupListener`) e negar se não for possível desembrulhar (trava de segurança falha fechada); teste com compartilhamento real sem download. | Como evitar: nunca usar `instanceof` para storages do Nextcloud; usar `getInstanceOfStorage`; todo controle de segurança precisa de um teste que o veja bloquear de verdade. | Arquivos: `lib/Service/FragmentCacheService.php`, `tests/Server/Api/FragmentApiTest.php`.

## [2.4] Erro capturado no cliente ainda aparece no console quando nasce no worker — 2026-12-06
Contexto: a árvore espacial era pedida quando o modelo entrava na lista (`onModels`), com `try/catch`. | Problema: o e2e da 2.2 (`problems == []` no console) falhou com "Fragments: Model not found" duas vezes, embora a tela funcionasse. | Causa raiz: o worker do fragments registra o erro no próprio console antes de rejeitar a promessa; o `catch` esconde a exceção, não o log. | Solução: `IfcEngine.readyIds` (só modelos que o worker já conhece) e o `TreePanel` só consulta esses. | Como evitar: não "tentar e capturar" consultas ao worker; esperar o sinal de pronto. Manter os e2e antigos (que exigem console limpo) na rodada de cada etapa. | Arquivos: `src/viewer/engine/IfcEngine.ts`, `src/viewer/ui/TreePanel.ts`.

## [3.1] Entidades repetitivas: gerar a partir de uma tabela de campos — 2026-12-06
Contexto: 8 entidades, 8 mappers e a migration das tabelas BCF. | Problema: o padrão do app exige `@method`, `addType` e `markFieldUpdated` por campo; à mão, é fácil esquecer um NOT NULL (LESSONS [1.1]). | Causa raiz: boilerplate do `Entity`. | Solução: gerar os arquivos de uma especificação única (campo, tipo, nulo) e cobrir com `EntityDefaultsTest` e o teste de mappers no banco. | Como evitar: ao acrescentar uma entidade, incluí-la em `EntityDefaultsTest::entities`. | Arquivos: `lib/Db/*`, `tests/Unit/Db/EntityDefaultsTest.php`.

## [3.2] Violação de unicidade dentro de transação aborta tudo no PostgreSQL — 2026-12-06
Contexto: criar apontamento com número sequencial por obra e GUID opcional do cliente, com nova tentativa em caso de colisão. | Problema: GUID repetido devolvia 500 em vez de 409; a repetição "no mesmo laço" falhava com "current transaction is aborted". | Causa raiz: no PostgreSQL um erro de SQL invalida a transação inteira; só `ROLLBACK` a recupera. | Solução: uma transação por tentativa (rollback e nova tentativa só para colisão do número) e checagem prévia do GUID para o 409. | Como evitar: nunca "tentar de novo" dentro da mesma transação; testar o caminho de colisão no banco real. | Arquivos: `lib/Service/Bcf/TopicService.php`.

## [3.2] Teste de contrato com o schema oficial acha desvios que teste de formato não acha — 2026-12-06
Contexto: 16 testes de API já passavam. | Problema: o contrato (draft-03 da buildingSMART) reprovou 4 respostas (null onde o schema pede texto, campo obrigatório ausente, lista de textos no lugar de objetos). | Causa raiz: o formato foi desenhado de memória. | Solução: serializador ajustado e `BcfContractTest` no CI (`dev/tools/fetch-bcf-schemas.sh` baixa no commit fixo, confere sha256; schemas não entram no repositório por causa da licença). | Como evitar: validar contra o artefato oficial antes de dar a API por pronta. | Arquivos: `lib/Service/Bcf/BcfSerializer.php`, `tests/Server/Api/BcfContractTest.php`.

## [3.2] Chave derivada do GUID: conflito detectado depois de gravar destrói o original — 2026-12-06
Contexto: revisão N3 pediu gravar a imagem antes da linha do ponto de vista (para não deixar órfã). | Problema: com GUID repetido, a gravação sobrescrevia a imagem do original e o tratamento de erro a apagava (o teste que escrevi para a correção pegou). | Causa raiz: o nome do arquivo vem do GUID, então "desfazer" mexe no arquivo de outro registro. | Solução: checar a existência do GUID antes de qualquer efeito colateral. | Como evitar: compensação só desfaz o que a própria operação criou; verificar duplicidade antes de gravar recursos nomeados por chave natural. | Arquivos: `lib/Service/Bcf/ViewpointService.php`.

## [3.3] Editor rico devolve entidades HTML; "Comment" com dois significados — 2026-12-06
Contexto: comentários com `NcRichContenteditable`, gravados como texto puro. | Problema: `<b>` digitado saía gravado como `&lt;b&gt;` (e o e2e que confere "HTML continua texto" pegou); o mesmo msgid "Comment" servia ao tipo de apontamento e ao botão, e a tradução do substantivo ficou errada no botão. | Causa raiz: o `parseContent` do componente só desfaz `&amp;`, `&nbsp;` e `<br>`; um msgid só para duas funções. | Solução: `decodeEditorText` antes de enviar e msgid distinto ("Post comment"). | Como evitar: testar com `<`, `&` e aspas em todo campo de texto rico; um msgid por função gramatical. | Arquivos: `src/services/mentions.ts`, `src/components/IssueDetail.vue`.

## [3.3] Listas do NcSelect em diálogos não aparecem no `getByRole` do Playwright — 2026-12-06
Contexto: e2e do formulário "Novo apontamento" (dentro de `NcDialog`). | Problema: `getByRole('option')` não achava as opções visíveis. | Causa raiz: a lista é anexada ao `<body>` e o diálogo aplica `aria-hidden` ao restante da página. | Solução: seletor CSS `[role="option"]` com `hasText`. | Como evitar: em diálogos, localizar opções por CSS. | Arquivos: `tests/e2e/issues.spec.ts`.

## [3.4] `<img>` não envia token CSRF; a That Open grava o vetor "para cima" fixo — 2026-12-06
Contexto: miniaturas de pontos de vista e conversão de câmera para a BCF. | Problema: as imagens da 3.3 só funcionariam com `requesttoken` (GET em rota sem `NoCSRFRequired` dá 412), o que nenhum `<img>` envia e que nenhum teste da 3.3 pegou (não havia ponto de vista com imagem na tela); a `Viewpoint.toJSON()` da That Open grava `camera_up_vector` (0,1,0) no espaço errado e a importação grava (0,0,0). | Causa raiz: o e2e da 3.3 não criava imagem; a biblioteca aproxima o up. | Solução: `NoCSRFRequired` só nessa leitura; conversão própria com o up real e ortogonalizado (`bcfSpace.ts`), testada com modelo deslocado e câmera "rolada". | Como evitar: todo recurso carregado por `<img>`/`<a href>` precisa de teste que o busque sem token; testar a ida e volta com câmera fora da origem e up não trivial. | Arquivos: `lib/Controller/BcfController.php`, `src/viewer/viewpoints/bcfSpace.ts`, `tests/e2e/viewer-viewpoints.spec.ts`.
