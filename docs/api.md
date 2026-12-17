# API interna (OCS)

> **Esta API não é pública.** Ela existe só para a interface do próprio app (decisão D5 do plano)
> e pode mudar a qualquer versão, sem aviso e sem compatibilidade. As rotas de matriz e regras
> (etapa 1.7) não são contrato: não se deve chamá-las de fora da interface. Não há OAuth, token próprio,
> CORS nem rota pública. Como em qualquer rota OCS do Nextcloud, ela aceita a sessão do navegador
> e as credenciais do próprio Nextcloud (login + senha de app), mas integrações externas não são
> suportadas na v1.

- **Prefixo:** `/ocs/v2.php/apps/bimcde/api/v1`
- **Cabeçalhos obrigatórios:** `OCS-APIRequest: true` (proteção CSRF do OCS; sem ele a resposta é
  412) e `Accept: application/json`.
- **Resposta:** envelope OCS padrão; os dados ficam em `ocs.data`.
- **Erros:** `ocs.data = {"message": "…"}`, traduzido para o idioma de quem chamou.
- **Especificação:** [`openapi.json`](../openapi.json), gerado por `composer run openapi`
  (`nextcloud/openapi-extractor`) a partir dos atributos e do PHPDoc de
  `lib/Controller/ProjectApiController.php`. O CI (`lint.yml`) falha se o arquivo estiver
  desatualizado.
- **Formatos:** `lib/ResponseDefinitions.php` (tipos `BimCde*`). As entidades são convertidas em
  `lib/Dto/Dto.php`. Campos internos (ids de arquivo, caminhos na conta de serviço, template,
  grupos gerenciados) não saem na API.

## Autorização

| Operação | Quem pode |
|---|---|
| Listar as próprias obras | qualquer usuário logado (vê só as obras de que participa) |
| Criar obra | administrador do Nextcloud ou membro de um grupo da configuração `project_creators` (ver o guia do administrador). Quem cria entra como `admin` da obra |
| Ler obra, equipes e participações ativas | qualquer participante da obra |
| Simular o próprio acesso | qualquer participante. Para quem não é `admin` da obra, `exists`/`isDir` só são verdadeiros se o próprio usuário enxerga o item, para que o simulador não revele o conteúdo do WIP de outras equipes |
| Ver a matriz de permissões (`GET …/permissions`) | qualquer participante |
| Mudar a matriz de permissões (`PUT …/permissions`) | papel `admin` na obra; só obra ISO ativa |
| Criar ou remover regra da máscara (`PUT`/`DELETE …/rules`) | papel `admin` na obra; só obra legada |
| Alterar a obra, criar equipe, adicionar ou encerrar participação, ver participações encerradas, simular outra pessoa, ver a auditoria | papel `admin` na obra |
| Ver o contexto CDE de um arquivo (`GET /files/{fileId}/context`, etapa 1.8) | o próprio usuário, só para itens que ele enxerga; item inexistente ou invisível dá 404 |
| Ver a lixeira da obra e pedir restauração (`GET`/`POST …/projects/{id}/trash`, etapa 1.10) | administrador da obra (vê todo o WIP) ou líder de equipe (só a pasta da própria equipe); outros papéis dão 403. Obra legada dá 400 |

**Não vazamento:** uma obra que não existe e uma obra de que o usuário não participa recebem a
**mesma** resposta (403, mesma mensagem), em todas as rotas. O código e o nome da obra nunca
aparecem no corpo do erro. Dentro de uma obra acessível, um item inexistente (participação,
usuário) dá 404.

| Status | Quando |
|---|---|
| 400 | dados inválidos (código, nome, papel, equipe ausente para papel de equipe, caminho com `..`, conta de serviço como membro, encerramento sem motivo) |
| 401 | sem login |
| 403 | sem acesso à obra ou sem o papel necessário |
| 404 | usuário, grupo, equipe ou participação não encontrados dentro de uma obra acessível |
| 409 | código, pasta, equipe ou participação já existem; participação já encerrada; último administrador da obra |
| 412 | falta o cabeçalho `OCS-APIRequest` |
| 500 | erro inesperado (detalhes só no log do servidor) |

## Autenticação

A interface usa a **sessão do navegador** com proteção CSRF. Como o app não tem autenticação própria
(decisão D5), quem decide quais credenciais valem é o núcleo do Nextcloud, igual para as rotas OCS e
para as rotas **fora do OCS** (`/index.php/apps/bimcde/…`: visualizador, revisões, pacotes,
apontamentos BCF, arquivo, entregas, metadados, auditoria, configuração):

- **sessão + `requesttoken`** (cabeçalho ou parâmetro): é o que a interface usa;
- **login + senha de aplicativo** (Basic auth) **com o cabeçalho `OCS-APIRequest: true`**: também é
  aceito nas rotas fora do OCS, porque o núcleo trata esse cabeçalho como prova anti-CSRF em qualquer
  rota (`OC\AppFramework\Http\Request::passesCSRFCheck`, NC 35). Sem o cabeçalho e sem
  `requesttoken`, a resposta é **412**.

Isso é coerente com o modelo de ameaça de `docs/security.md`: um site de terceiros não consegue
mandar o cabeçalho personalizado sem *preflight* de CORS (que o app não libera), e a autorização
por obra, papel e equipe é a mesma qualquer que seja a credencial. Por isso o app **não** bloqueia
essa combinação; bloquear exigiria interceptar a autenticação do núcleo só para recusar uma
credencial que o próprio Nextcloud emite e que o administrador controla (pode revogar senhas de
aplicativo e exigir 2FA). Ainda assim, **não é API suportada**: sem contrato, versão nem garantia
de compatibilidade. Onde as seções abaixo dizem "exigem sessão e o token CSRF", leia "sessão com
`requesttoken`, ou senha de aplicativo com `OCS-APIRequest: true`".

## Páginas (HTML, não são API)
- `GET /apps/bimcde/viewer?project=<CÓDIGO>&files=<id,id,…>&issue=<guid>&viewpoint=<guid>`: página do visualizador IFC/PDF (etapas 2.1 e 3.4). Exige login; todos os parâmetros são opcionais e saneados (até 20 IDs; `issue` e `viewpoint` só passam se forem GUIDs). Com `issue`, a página abre os modelos IFC do apontamento (se `files` vier vazio) e reproduz o ponto de vista. Ver `docs/architecture.md` ("Página do visualizador").

## Conteúdo de arquivos e cache de fragments (etapa 2.2)
Rotas internas do visualizador, **fora do OCS** (as respostas são binárias): `/index.php/apps/bimcde/api/v1/files/{fileId}/…`. Exigem sessão e o token CSRF (`requesttoken`); não são API pública. O `fileId` é resolvido na home de quem pede: quem não enxerga o arquivo recebe **404**, como se ele não existisse.

| Rota | Resposta |
|---|---|
| `GET …/content` | O arquivo (`.ifc`, `.pdf`, `.png`, `.jpg`, `.jpeg`; outros tipos: 415), com `ETag` e `X-Bimcde-Etag` (etag da versão lida). 403 se o arquivo chegou por um compartilhamento com download desligado. |
| `GET …/fragments` | O `.frag` em cache para a versão atual do `.ifc`, com `X-Bimcde-Fragments-Source: shared` ou `user`. 404 se não há cache. |
| `PUT …/fragments?etag=<etag>` | Corpo = o `.frag` (binário). 201 `{"source": "shared"|"user"}`; 400 etag ou corpo inválidos; 404 arquivo invisível; 409 o etag não é mais o do arquivo; 413 acima de `fragments_max_mb` ou da cota do usuário (`fragments_user_max_mb`); 429 limite de 10 gravações por minuto. |

## Nomenclatura e classificação (etapa 5.2)
Rotas internas, **fora do OCS**: `/index.php/apps/bimcde/api/v1/projects/{id}/…`. Exigem sessão e o token CSRF; não são API pública. Quem não participa da obra (ou a obra não existe) recebe **403**.

| Rota | Quem | Resposta |
|---|---|---|
| `GET …/naming` | participante | `{convention: {delimiter, fields[]}, custom, classification_count}`; sem convenção gravada vale o padrão (com o código da obra) e `custom` é `false` |
| `PUT …/naming` | `admin` | corpo `{delimiter: "-"\|"_", fields: [{key, label_pt, label_en, required, codes[], charset, min, max}]}`; 400 com mensagem traduzida se a configuração é inválida; grava e audita (`naming.changed`) |
| `POST …/naming/validate` | participante | corpo `{filename}`; `{valid, errors: [{field, kind, value, message}]}` com a mensagem no idioma de quem pergunta (`kind`: `missing`, `extra`, `invalid`, `empty_name`) |
| `GET …/classifications?q=&limit=` | participante | `{items: [{code, description}], total}`; busca em código e descrição, sem diferenciar caixa (até 50) |
| `PUT …/classifications` | `admin` | corpo `{csv}` (`codigo;descricao`, UTF-8, até 2 MB e 20 000 linhas); substitui a tabela inteira, tudo ou nada; 400 lista as linhas com defeito; 413 acima dos limites; 10 importações por hora por usuário; audita (`classification.imported`) |

Regra de um campo: **lista de códigos** (comparação exata) **ou** conjunto de caracteres (`digits`, `letters`, `upper_alnum`, `alnum`) com comprimento entre `min` e `max`. Não há expressão regular escrita pelo administrador (risco de negação de serviço). Ver `docs/naming.md`.

## Fluxo de revisão (etapa 5.3)
Rotas internas, **fora do OCS**: `/index.php/apps/bimcde/api/v1/projects/{id}/…`. Exigem sessão e o token CSRF; não são API pública. Quem não participa da obra recebe **403**; recurso inexistente ou invisível, **404**; conflito de estado (já decidido, já em revisão), **409**; falha ao copiar, **500** com mensagem e o pedido volta para `pending`. Ver `docs/workflow.md`.

| Rota | Quem | Resposta |
|---|---|---|
| `GET …/reviews?status=open\|all` | participante | `{reviews: [...]}` só das equipes de que o usuário participa (o `admin` vê os metadados de todas) |
| `POST …/reviews` | membro ou líder da equipe dona | corpo `{fileId, suitability_code, title?, classification_code?, description?}`; 201 com o pedido; 400 nome fora da convenção, adequação inválida, arquivo fora do WIP da equipe; 409 contêiner já em revisão ou arquivado; 120 por hora por usuário |
| `GET …/reviews/{reviewId}` | equipe dona ou `admin` | o pedido, com `container`, estados no idioma de quem lê |
| `POST …/reviews/{reviewId}/approve` | `team_lead` da equipe | corpo `{comment?, checked?: string[]}` (`checked` = chaves dos critérios do checklist confirmados); 400 se uma verificação automática bloqueia (esquema IFC fora do aceito) ou falta confirmar um critério obrigatório (o pedido continua `pending`); 403 se for o autor (sem `allow_self_approval`); 409 se já decidido; pode devolver `status: "approving"` quando assíncrono. O pedido traz `checklistResult` (`automatic[]`, `manual[]`) e `blockers[]` (só para quem decide) |
| `POST …/reviews/{reviewId}/reject` | `team_lead` da equipe | corpo `{reason, changes[]}`; `reason` obrigatório; até 20 alterações |
| `POST …/reviews/{reviewId}/cancel` | autor (da equipe) ou líder | só em `pending` |
| `GET …/reviews/{reviewId}/content` | só a equipe dona | o arquivo congelado (stream); só enquanto o pedido tem conteúdo em staging |
| `POST …/containers/{containerId}/withdraw` | `team_lead` da equipe | contêiner compartilhado volta ao WIP; a revisão continua visível |
| `GET …/containers` | participante | contêineres visíveis (`admin`/`lead`/`appointing`: todos; demais: os da equipe e os já compartilhados), com o código no idioma de quem lê (`C01`/`S01`) |
| `GET …/suitability` | participante | códigos de adequação do estado Compartilhado, rótulos no idioma de quem lê |
| `GET …/containers/{containerId}` | quem vê o contêiner (`admin`/`lead`/`appointing`: todos; `reader`: só publicados; demais: os da equipe e os já compartilhados) | `{container, history[]}`: metadados (estado e código no idioma de quem lê, adequação, classificação, equipe, `wipFileId`/`sharedFileId` só se o usuário pode abrir) e a linha do tempo imutável (decisão, código, revisão, versão, autor, data, comentário, alterações pedidas, `sha256`, tamanho, `fileId` da cópia aberta pelo usuário). Contêiner invisível: 404 |
| `GET /index.php/apps/bimcde/api/v1/files/{fileId}/container` | quem enxerga o arquivo | mesma resposta, a partir de um arquivo; `{container: null, history: []}` se o arquivo não é de um contêiner; 404 se o usuário não o enxerga |
| `PUT …/workflow` | `admin` | corpo `{allow_self_approval}`; audita `workflow.settings_changed` |
| `GET …/review-checklist` | participante | `{ifcSchemas[], knownSchemas[], categories[], items[]}`; cada item com `key`, `category`, `label` (no idioma de quem lê), `required`, `enabled`, `custom` |
| `PUT …/review-checklist` | `admin` | corpo `{ifc_schemas: string[], items: [{key, category?, required, enabled, text?}]}`; `ifc_schemas` vazio = qualquer esquema; chaves: os seis critérios padrão ou `custom-<id>` com `category` e `text` (até 200 caracteres, no máximo 20 próprios); 400 se inválido; audita `review.checklist_changed` |

## Pacotes de entrega (etapa 5.5)
Rotas internas, fora do OCS, com sessão e CSRF (`/index.php/apps/bimcde/api/v1/projects/{id}/…`). Não participante: **403**; pacote ou contêiner invisível: **404**; estado que já mudou ou contêiner em outro pacote: **409**; falha ao publicar: **500** e o pacote continua `accepting` (é retomado). Ver `docs/packages.md`.

| Rota | Quem | Resposta |
|---|---|---|
| `GET …/packages` | participante | `{items: [...], candidates: [...]}`: os pacotes visíveis ao usuário (com `items`, `actions` e códigos no idioma de quem lê) e os contêineres que ele pode pôr num novo pacote |
| `POST …/packages` | `admin`, `lead`, `team_lead` | corpo `{title, milestone?, containerIds[]}`; 201 com o rascunho; 400 título vazio, lista vazia ou inválida, mais de 200 itens; 409 contêiner já em outro pacote |
| `GET …/packages/{packageId}` | quem vê o pacote | o pacote |
| `PUT …/packages/{packageId}` | quem criou ou `admin`/`lead` | troca título, marco e contêineres do rascunho; 409 se já foi enviado |
| `DELETE …/packages/{packageId}` | idem | só rascunho |
| `POST …/packages/{packageId}/submit` | idem | congela os itens (`sha256`, tamanho, revisão); 400 se um arquivo não confere |
| `POST …/packages/{packageId}/authorize` | `lead` | corpo `{comment?}`; 409 se não está `submitted` |
| `POST …/packages/{packageId}/reject` | `lead` (em `submitted`) ou `appointing` (em `authorized`) | corpo `{reason}`, obrigatório; libera os contêineres |
| `POST …/packages/{packageId}/accept` | `appointing` | corpo `{comment?}`; publica na hora ou devolve `status: "accepting"` quando vai para o job |
| `GET …/packages/{packageId}/transmittal` | quem vê o pacote | PDF do relatório (`application/pdf`, `nosniff`); 400 para rascunho. Exige o token CSRF: a interface baixa pelo `axios` (`downloadFile`), não por link direto |

## Rotas

Exemplos com dados fictícios. `$U` é o usuário logado.

### `GET /projects`
Obras de que `$U` participa, ordenadas pelo código.

```json
[{"id": 7, "code": "OBR1", "name": "Obra Exemplo", "description": null, "status": "active",
  "mode": "iso", "createdAt": 1796428800, "createdBy": "gestor1", "roles": ["team_member"], "mask": false,
  "teams": [{"id": 21, "code": "ELE", "name": "Elétrica", "organization": null}]}]
```

`roles` são os papéis de `$U` na obra. `mask` (booleano) diz se a máscara de storage da obra
legada está ligada.

### `POST /projects`
Parâmetros: `code` (2 a 16 letras maiúsculas, dígitos ou hífens), `name`,
`template` (padrão `iso-ptbr`; também `iso-en`), `description` (opcional). Resposta 201 com a
obra, já com `roles: ["admin"]`.

### `GET /projects/{id}` · `PATCH /projects/{id}`
`PATCH` aceita `name` e `description` (ambos opcionais; `description=''` apaga). O código, a
estrutura e os grupos não mudam. A alteração é registrada na auditoria (`project.updated`, com
o valor antigo e o novo). Uma obra encerrada não pode ser alterada (400).

### `GET /projects/{id}/members` · `POST /projects/{id}/members`
`GET` lista as participações ativas; `?all=1` (só `admin`) inclui as encerradas, com
`endedAt`, `endedBy` e `endReason`.

`POST`: `principalType` (`user` ou `group`), `principalId`, `role` (`admin`, `appointing`,
`lead`, `team_lead`, `team_member`, `reader`) e `teamId` (obrigatório para `team_lead` e
`team_member`).

```json
{"id": 31, "principalType": "user", "principalId": "ele1", "displayName": "Ele 1",
 "role": "team_member", "teamId": 21, "addedAt": 1796428900, "addedBy": "gestor1",
 "endedAt": null, "endedBy": null, "endReason": null}
```

### `DELETE /projects/{id}/members/{memberId}`
Encerra a participação (o registro é mantido). Parâmetro **obrigatório** `reason`: ausente ou só
com espaços dá 400 (a mesma regra vale para a interface e para `occ bimcde:member:remove`, que exige
`--reason`). Uma participação de outra obra dá 404; encerrar de novo dá 409.

**Último administrador:** encerrar a última participação `admin` da obra dá **409** ("Este é o
último administrador da obra…"). Conta como administrador restante outra participação `admin` ativa
de uma conta existente e habilitada, ou de um grupo com ao menos uma conta habilitada (a conta de
serviço não conta). Não existe troca de papel: "rebaixar" um administrador é encerrar a participação
`admin` e adicionar outra, então a mesma trava cobre o rebaixamento. Só o encerramento automático
(conta ou grupo excluídos no Nextcloud) passa sem a trava; a obra é então recuperada com
`occ bimcde:member:add <obra> <conta> admin`.

### `GET /projects/{id}/teams` · `POST /projects/{id}/teams`
`POST`: `code`, `name`, `organization` (opcional). Cria a pasta WIP, o grupo e o
compartilhamento da equipe. Obras legadas não aceitam equipes novas (400).

### `GET /projects/{id}/access?path=…&user=…`
Simulador. `path` é relativo à pasta da obra (`''` = a pasta da obra); `user` é opcional (padrão
`$U`; outro usuário exige `admin`). Mesmos dados do `occ bimcde:access:check`:

```json
{"path": "WIP/ELE", "exists": true, "isDir": true, "memberships": ["team_member@ELE"],
 "groups": ["bimcde-7-membros", "bimcde-7-eq-ELE"],
 "shares": [{"kind": "wip", "team": "ELE", "group": "bimcde-7-eq-ELE", "source": "WIP/ELE",
             "permissions": 15, "member": true}],
 "effective": 15, "userPath": "/CDE/OBR1 – Em andamento – ELE", "layer2": 1,
 "layer2Active": false, "structural": true}
```

`effective` é a permissão que o Nextcloud dá de fato (bits de `OCP\Constants::PERMISSION_*`), ou
`null` se o usuário não enxerga o item.

### `GET /projects/{id}/permissions`
Qualquer participante. Devolve a matriz de permissões da obra:
`mode` (`iso` ou `legacy`), `mask`, `columns` (`[{key, path}]`), `rows` (`[{role, cells[]}]`),
`rules` (`[{subject, path, permissions}]`) e `structural` (pastas estruturais, protegidas contra
renomear e apagar).

- Obra ISO: as células vêm dos shares gravados pelo app e dos grupos gerenciados (camada 1).
- Obra legada: as regras da máscara (camada 2) e o caminho de cada coluna.

A forma abaixo é ilustrativa (uma obra legada com a máscara ligada); o contrato exato está no
`openapi.json`:

```json
{"mode": "legacy", "mask": true, "columns": [], "rows": [],
 "rules": [{"subject": "team:ELE", "path": "ELE", "permissions": "rwc"}],
 "structural": ["ELE", "ARQ"]}
```

Nas obras ISO, cada linha traz também `levels` (nível configurado por coluna: `none`, `read`,
`write` ou `null` na coluna não editável) e `options` (níveis que o administrador pode escolher;
vazio = célula travada ou obra encerrada); `sensitive` lista as áreas que exigem confirmação.

### `PUT /projects/{id}/permissions`
Muda o nível de um papel numa área (ADR-011). Só `admin`, só obra ISO ativa. Parâmetros:

- `role`: papel; `area`: `mgmt`, `shared`, `published`, `archived`, `reference` ou `wip_other`;
- `level`: `none`, `read` ou `write`, dentro de `options` da célula (fora disso, 400);
- `confirmed`: obrigatório e `true` nas áreas de `sensitive` (sem ele, 400).

Resposta 200 com o mesmo objeto de `GET …/permissions`, já aplicado (shares e grupos de papel).
Obra encerrada dá 409. Gera a auditoria `project.permissions_changed` (`role`, `area`, `from`,
`to`, `confirmed`).

```json
{"role": "team_member", "area": "published", "level": "write", "confirmed": true}
```

### `PUT /projects/{id}/rules`
Cria ou substitui uma regra da máscara. Só `admin`, só obra legada (400 em obra ISO). Parâmetros:

- `subject`: `team:<EQUIPE>`, `role:<papel>` ou `role:<papel>@team:<EQUIPE>` (ex.: `team:ELE`);
- `path`: pasta relativa à pasta da obra (`''` = a pasta da obra); `..` é recusado;
- `permissions`: letras `r`, `w`, `c`, `d`. Letra desconhecida, caminho ou sujeito inválido dão 400.

Resposta 200 com o mesmo objeto de `GET …/permissions`, já atualizado. Gera a auditoria `acl.set`.

```json
{"subject": "team:ELE", "path": "ARQ/Coord", "permissions": "rwc"}
```

### `DELETE /projects/{id}/rules`
Remove a regra identificada por `subject` e `path`. Só `admin`, só obra legada. Regra
inexistente dá 404. Resposta 200 com o mesmo objeto de `GET …/permissions`. Gera a auditoria
`acl.removed`.

### `GET /projects/{id}/audit?limit=50&offset=0`
Só `admin`. Do registro mais recente para o mais antigo; `limit` de 1 a 200.

```json
{"total": 12, "entries": [{"id": 88, "actor": "gestor1", "action": "member.ended",
  "objectType": "member", "objectId": "31", "data": {"reason": "fim do contrato"},
  "createdAt": 1796429000}]}
```

### `GET /files/{fileId}/context`
Usada pela aba CDE do app Arquivos (etapa 1.8; classe `lib/Controller/FileApiController.php`,
serviço `lib/Service/FileContextService.php`). Devolve onde um arquivo ou pasta está no CDE, com
o papel e o acesso de `$U`. Não é contrato: a aba é o único cliente.

- O `fileId` é procurado primeiro na pasta do próprio usuário. Se ele não enxerga o item, a
  resposta é 404, igual à de um item inexistente.
- Depois, o app procura entre as obras de que `$U` participa a que contém o item.
- `permissions` são os bits efetivos que o Nextcloud dá a `$U` (já com a máscara da camada 2).
- `canWrite` é verdadeiro se `$U` pode alterar o arquivo (UPDATE em arquivo, CREATE em pasta).
- `area` é `wip`, `staging`, `mgmt`, `shared`, `published`, `archived`, `reference`, `root` ou
  `legacy`, e `null` fora de obra.

```json
{"inProject": true,
 "project": {"id": 7, "code": "OBR1", "name": "Obra Exemplo", "mode": "iso"},
 "area": "wip",
 "team": {"code": "ELE", "name": "Elétrica"},
 "roles": ["team_member"],
 "permissions": 15,
 "canWrite": true,
 "isDir": false,
 "name": "arquitetura.ifc"}
```

Item fora de obra (por exemplo, numa pasta pessoal): `inProject` é `false` e `project`, `area` e
`team` são `null`.

| Status | Quando |
|---|---|
| 200 | contexto devolvido |
| 401 | sem sessão |
| 404 | item inexistente ou que `$U` não enxerga |
| 500 | erro inesperado (detalhes só no log do servidor) |

### `GET /models?project=<código>`
Lista os modelos IFC de uma obra que o usuário pode abrir no visualizador (federação, etapa 2.3;
classe `lib/Controller/ModelApiController.php`, serviço `lib/Service/ProjectModelsService.php`). Só
a interface do viewer a usa; não é contrato.

- `project` é o código da obra (`[A-Za-z0-9-]{1,32}`, sem diferenciar maiúsculas); fora do padrão, 400.
- Obra inexistente e obra de que `$U` não participa dão a mesma resposta (403).
- A busca percorre a pasta da obra como a conta dona, mas **cada arquivo só entra na resposta se
  `$U` o enxerga com leitura** (resolvido na home de `$U`, como nas rotas de conteúdo). O WIP de
  outras equipes, `_STAGING`, a lixeira e o que a máscara esconde nunca aparecem.
- Só arquivos `.ifc` (extensão sem diferenciar maiúsculas), no máximo 500, ordenados por área
  (Publicado, Compartilhado, Em andamento, legado) e caminho. `path` é o caminho **na home de `$U`**
  (nunca o da conta dona, que revelaria pastas que `$U` não vê). Limite de 30 chamadas por minuto.

```json
[{"fileId": 23469, "name": "arquitetura.ifc", "path": "CDE/OBR1 – Em andamento – ARQ/arquitetura.ifc",
  "area": "wip", "team": {"code": "ARQ", "name": "Arquitetura"}, "size": 12288, "mtime": 1796429000}]
```

| Status | Quando |
|---|---|
| 200 | lista (pode ser vazia) |
| 400 | código de obra fora do padrão |
| 401 | sem sessão |
| 403 | obra inexistente ou sem participação |
| 500 | erro inesperado (detalhes só no log do servidor) |

### `GET /projects/{id}/trash`
Itens excluídos do WIP que `$U` pode ver e restaurar (etapa 1.10; classe `lib/Controller/TrashApiController.php`, serviço `lib/Service/ProjectTrashService.php`). Usada pela aba "Lixeira da obra". Não é contrato.

- Só obras ISO. Obra legada dá 400.
- Escopo por papel: `admin` da obra vê todo o WIP; `team_lead` vê só a pasta WIP da própria equipe (`team` é o filtro opcional); os demais papéis dão 403.
- Parâmetros: `team` (código da equipe, opcional), `limit` (padrão 50, até 200), `offset` (padrão 0).
- `available` é `false` quando `TrashGateway` não consegue acessar a lixeira da conta de serviço; nesse caso `items` vem vazio.
- Só itens da raiz da lixeira aparecem como restauráveis. `deletedBy` pode ser `null`.

```json
{"available": true, "total": 1,
 "items": [{"trashName": "planta.ifc.d1796430000", "fileId": 905, "name": "planta.ifc",
            "path": "WIP/ELE", "team": "ELE", "isDir": false, "size": 2048,
            "mime": "application/octet-stream", "deletedAt": 1796430000,
            "deletedBy": {"uid": "ele1", "name": "Ele 1"}}]}
```

| Status | Quando |
|---|---|
| 200 | página de itens |
| 400 | obra legada (sem lixeira) |
| 401 | sem login |
| 403 | obra inexistente, sem acesso ou sem o papel necessário (mesma resposta) |
| 500 | erro inesperado |

### `POST /projects/{id}/trash`
Pede a restauração de um item. Parâmetros: `trashName` (nome do item na lixeira, como em `GET`) e `fileId`. O servidor não confia no cliente: resolve o item pela lixeira e pelo escopo de `$U`. A restauração é feita depois, em segundo plano, pelo cron, como a conta de serviço (`RestoreTrashItemJob`).

```json
{"trashName": "planta.ifc.d1796430000", "fileId": 905}
```

Resposta 202, com o pedido aceito na fila:

```json
{"queued": true}
```

Gera a auditoria `trash.restore_requested`. Quando o job termina, grava `trash.restore_done` ou `trash.restore_failed` e avisa `$U` por notificação. A restauração **nunca sobrescreve**: se o nome já existe, o item volta como "nome (restored).ext".

| Status | Quando |
|---|---|
| 202 | restauração agendada |
| 400 | obra legada (sem lixeira) |
| 401 | sem login |
| 403 | obra inexistente, sem acesso ou sem o papel necessário (mesma resposta) |
| 404 | item não encontrado na lixeira da obra, ou fora do escopo de `$U` |
| 409 | obra encerrada |
| 500 | erro inesperado |

---

# API interna de apontamentos (formato BCF-API 3.0)

> **Também não é pública.** Rotas só para a interface do app, com **sessão do Nextcloud + token CSRF**
> (cabeçalho `requesttoken`); sem OAuth, sem CORS, sem `PublicPage`. O JSON imita a
> [BCF-API 3.0](https://github.com/buildingSMART/BCF-API) (nomes de campos, viewpoints, `authorization`)
> para facilitar o import/export `.bcfzip` (3.6/3.7) e deixar a porta aberta a uma futura API; o contrato
> é verificado contra os JSON Schemas oficiais (`BcfContractTest`). Não são rotas OCS: o envelope é
> o JSON puro, como no BCF, e os erros são `{"message": "…"}` (traduzido).

- **Prefixo:** `/index.php/apps/bimcde/bcf/3.0/projects/{projectCode}/` (`projectCode` = código da obra).
- **Datas:** RFC 3339 em UTC (`2026-12-31T00:00:00Z`); no corpo aceita-se também só a data.
- **Resposta de erro:** 400 (dado inválido, `$filter` malformado), 403 (sem sessão de obra, sem o papel; a mesma
  resposta para obra inexistente), 404 (apontamento, comentário ou ponto de vista inexistente **nesta obra**),
  409 (GUID repetido), 412 (CSRF ausente), 413 (corpo grande), 429 (limite de requisições).
- **Quem usa:** só papéis diferentes de `reader` leem e criam apontamentos; leitores e não participantes recebem 403 em tudo.

| Rota | Verbo | O que faz | Quem |
|---|---|---|---|
| `extensions` | GET / PUT | listas da obra (tipos, status, rótulos, prioridades, etapas); PUT substitui só as chaves enviadas | qualquer papel que vê apontamentos / só `admin` |
| `topics` | GET | lista; `$filter`, `$orderby`, `$top` (1–500), `$skip`, `includeAuthorization=true` | idem |
| `topics` | POST | cria; `server_assigned_id` sequencial (`OBR1-0042`); aceita `guid`, `files`, `document_references` | todos menos `reader` |
| `topics/{guid}` | GET / PUT / DELETE | PUT altera só os campos enviados; DELETE apaga o apontamento e tudo que depende dele | PUT: autor, `lead`, `admin`; o **responsável** só muda o status; DELETE: `admin` |
| `topics/{guid}/events` | GET | histórico (criado, status, responsável, comentário…) | qualquer papel que vê |
| `topics/{guid}/files` | PUT | substitui a lista de arquivos (por `file_id`) | quem pode editar |
| `topics/{guid}/document_references` | PUT | substitui as referências (`url` **ou** `file_id`) | quem pode editar |
| `topics/{guid}/related_topics` | PUT | substitui as ligações (`[{"related_topic_guid": …}]`) | quem pode editar |
| `topics/{guid}/comments` | GET / POST | lista / cria (até 10 000 caracteres, texto puro; até 500 por apontamento) | todos menos `reader` |
| `…/comments/{guid}` | PUT / DELETE | PUT: só o autor; DELETE: autor, `lead` ou `admin` | — |
| `topics/{guid}/viewpoints` | GET / POST | lista / cria (até 30 por apontamento, 512 KB cada) | POST: todos menos `reader` |
| `…/viewpoints/{guid}` | GET / DELETE | DELETE: autor, `lead` ou `admin` | — |
| `…/viewpoints/{guid}/snapshot` | GET | a imagem (`image/png` ou `image/jpeg`, `nosniff`) | qualquer papel que vê; **sem exigir o token CSRF** (o `<img>` do navegador não o envia), só a sessão |

### Exportação `.bcfzip` (3.6)

`GET /index.php/apps/bimcde/bcf/export/{código}?version=3.0|2.1&$filter=…` devolve um `application/zip`
(`<código>-issues-<versão>.bcfzip`). Mesma sessão + CSRF das demais rotas (o app baixa pelo cliente HTTP, não por link);
mesma regra de acesso (qualquer papel que vê apontamentos; 403 para leitor e não participante); limite de 10 exportações por minuto por
usuário; até 5000 apontamentos (acima, 400 pedindo para filtrar). `version` omitida = `3.0`, outra → 400. O `$filter` é o da lista. Os autores saem pelo
e-mail da conta (ou o uid). A exportação é registrada na auditoria (`bcf.exported`).

### Importação `.bcfzip` (3.7)

`POST /index.php/apps/bimcde/bcf/import/{código}` (`multipart/form-data`, sessão + CSRF) com o campo `file` (o `.bcfzip`) e
`policy` = `skip` (padrão) | `overwrite` | `duplicate`, a regra para um apontamento do arquivo cujo GUID **já existe na obra**:
`skip` ignora; `overwrite` atualiza os campos (só de quem pode editar o apontamento: autor, `lead`, `admin`) e acrescenta os comentários e
pontos de vista que faltam, sem apagar nada; `duplicate` cria um apontamento novo com GUID novo. Um GUID que existe em **outra obra** nunca é
tocado: o apontamento entra com GUID novo (`duplicated`). Quem pode criar apontamentos pode importar (403 para leitor e não participante); 5 importações por
minuto por usuário; erro de arquivo → 400 com `message` traduzida (não é zip, inseguro, versão não suportada, sem `markup.bcf`), grande demais → 413.

Resposta `200`:

```json
{
  "version": "3.0",
  "policy": "skip",
  "counts": {"topics": 2, "created": 1, "duplicated": 0, "updated": 0, "skipped": 1, "denied": 0, "failed": 0, "comments": 3, "viewpoints": 1},
  "topics": [{"guid": "…", "title": "Colisão no eixo B", "result": "created", "notes": ["O valor de tipo \"Info\" não está na lista da obra; foi usado \"comment\"."]}],
  "warnings": ["Viewpoint …: 1 component(s) without a valid IFC GUID were ignored."]
}
```

`result` ∈ `created`, `duplicated`, `updated`, `skipped`, `denied`, `failed`; `topics` traz até 300 linhas (os totais em `counts` são completos) e `warnings` até 200.
Cada apontamento é gravado numa transação; um que falha vira `failed` e não impede os demais. A importação é registrada na auditoria (`bcf.imported`) e cada
apontamento recebe o evento `imported` no histórico (quem importou, versão do arquivo, GUID e autor originais).

Defesas do pacote (`BcfPackage`): nada é extraído para o disco; limites de 256 MB de zip, 30 000 entradas, 1 GB declarado, 20 MB por XML, 4 MB por imagem e
**512 MB realmente descomprimidos por importação** (reler a mesma entrada gasta orçamento; uma entrada que rende mais do que o cabeçalho declara é recusada); XML só
em UTF-8/ASCII/Latin-1 e sem `DOCTYPE` (conferido também depois de interpretar); até 5000 elementos filhos por apontamento e 30 000 componentes por ponto de vista.
Tetos por importação: 5000 apontamentos, 50 000 comentários, 10 000 pontos de vista e 10 minutos; o que passar disso não é processado e o relatório diz como continuar
(importar de novo com `skip`). Na política `overwrite` só entram os campos que o arquivo traz: sem situação, tipo ou título o valor atual é mantido, e o mesmo vale para
um valor fora das listas da obra.

## Pontos de vista

`POST …/viewpoints` aceita `perspective_camera` **ou** `orthogonal_camera`, `lines`, `clipping_planes`,
`components` (`selection`, `visibility`, `coloring`), `snapshot` (`snapshot_type` `png`/`jpg`, `snapshot_data` em base64, máx. 4 MB)
e, para PDF, `kind: "pdf"` + `pdf_markup` (`file_id`, `page`, `rect` normalizado 0–1, `shapes`). O `file_id` precisa
ser de um arquivo que **quem cria** enxerga. Campos desconhecidos são descartados. Os `ifc_guid` são validados (22 caracteres base64 do IFC).

**Convenções do ponto de vista 3D gravado pelo visualizador (3.4):** coordenadas e vetores no espaço do IFC/BCF (Z para cima), já descontada a matriz de coordenação base dos modelos; `camera_direction` e `camera_up_vector` unitários e ortogonais; `orthogonal_camera.view_to_world_scale` é a altura da janela em metros; em `clipping_planes`, `direction` aponta para o lado **removido**; `visibility` grava a lista menor (`default_visibility` verdadeiro com os ocultos, ou falso com os visíveis, até 20000 itens) e `coloring[].color` é `RRGGBB`.

## Filtros OData (subconjunto)

`$filter` aceita comparações `eq`, `ne`, `gt`, `ge`, `lt`, `le` entre um campo e um literal (`'texto'`, `null`, data), ligadas por `and`, e
`labels/any(l:l eq 'x')`. Campos: `topic_status`, `topic_type`, `priority`, `assigned_to`, `creation_author`, `modified_author`, `stage`,
`server_assigned_id`, `title`, `creation_date`, `modified_date`, `due_date`. `$orderby` aceita os mesmos campos (`asc`/`desc`).
Qualquer outra coisa (`or`, `;`, campo fora da lista, texto sem fechar aspas) → **400** sem tocar no banco; os valores sempre vão
como parâmetros da consulta.

## Exemplo

```json
POST /index.php/apps/bimcde/bcf/3.0/projects/OBR1/topics
{"title": "Colisão no eixo B", "topic_type": "clash", "priority": "high", "assigned_to": "usuario2", "labels": ["estrutura"]}

201
{"guid": "…", "server_assigned_id": "OBR1-0001", "topic_status": "open", "creation_author": "usuario1",
 "files": [], "document_references": [], "related_topics": [],
 "authorization": {"topic_actions": ["update", "updateRelatedTopics", "createComment", "createViewpoint"]}}
```

Arquivos que o usuário não enxerga aparecem sem nome (`{"file_id": 905, "visible": false}`), para o apontamento não vazar nomes do WIP de outras equipes.
Num ponto de vista de PDF cujo arquivo o usuário não enxerga, a imagem (`snapshot`, e a rota `…/snapshot` → 404) e a marcação (`pdf_markup`) também são omitidas; `file_id` vira `null`.

## Regras acrescentadas na revisão da fase 3

- **Obra encerrada é somente leitura**: criar, alterar, comentar, excluir, importar e salvar as listas da obra (`PUT …/extensions`) respondem **409**.
- **Listas da obra** (`PUT …/extensions`): códigos de tipo, situação e prioridade até 32 caracteres, demais campos até 64, sem espaços nas pontas; a mudança é auditada (`bcf.extensions_changed`, valores antes e depois).
- **Texto**: título, descrição, rótulos e comentários perdem caracteres de controle (exceto quebra de linha e tabulação) e espaços nas pontas.
- **Histórico**: excluir comentário ou ponto de vista de outra pessoa grava o evento `comment_deleted` / `viewpoint_deleted` (autor e texto no histórico) e a auditoria `bcf.comment_deleted` / `bcf.viewpoint_deleted`; editar comentário guarda o texto anterior (`previous`).
- **Exportação**: no máximo 5000 apontamentos por arquivo e 512 MB gravados (acima disso → 413 com orientação para filtrar); o XML vai para arquivos temporários e o zip é montado em fluxo. Título vazio sai como `(untitled)`; BCF 2.1 marca `isExternal="true"` nas referências por URL.

## Arquivamento, retenção e encerramento (etapa 5.6)
Rotas internas, fora do OCS, com sessão e CSRF. Não participante: **403**; contêiner invisível: **404**; estado que impede a ação (já arquivado, revisão ou pacote em andamento, arquivo que não confere, obra encerrada, pendências): **409**; prazo fora de 0–100: **400**. Ver `docs/archive.md`.

| Rota | Quem | Resposta |
|---|---|---|
| `POST …/containers/{containerId}/archive` | `admin` | corpo `{reason?}`; devolve o contêiner (`state: archived`); 409 se há revisão ou pacote aberto, se já está arquivado ou se um arquivo não confere com o `sha256` registrado (nada é movido) |
| `GET …/retention` | `admin`, `lead` | `{years, warnDays, expiring, expired, items: [{id, containerId, title, teamCode, archivedAt, expiresAt, status}]}`; `status` = `ok`, `expiring` (≤ 90 dias) ou `expired`; `expiresAt` nulo sem prazo |
| `PUT …/retention` | `admin` | corpo `{years}` (0–100); devolve o mesmo formato do GET |
| `GET …/closure` | `admin` | `{canClose, closed, blockers[], counts, closure}`; `closure` = `{closed_at, closed_by, reason, shares, wip, report}` ou nulo |
| `POST …/close` | `admin` | corpo `{reason?}`; encerra e executa as etapas (retomável); devolve `{warnings[], complete}` + o formato do GET `closure`; 409 com pendências ou se já está encerrada e completa |

## Plano de entregas (etapa 5.8)

Rotas internas, fora do OCS, com sessão e CSRF. Leitor ou não participante: **403**; papel sem permissão de edição: **403**; item inexistente: **404**; ID fora da convenção, data inválida, estado-alvo desconhecido, arquivo ilegível: **400**; mesmo ID e estado-alvo já previstos: **409**; corpo da importação maior que 6 MB: **413**. Ver `docs/deliverables.md`.

| Rota | Papel | Observação |
|---|---|---|
| `GET …/deliverables` | participante (menos leitor) | `{items, indicators, teams, canEdit, canSeeAll, today}`; cada item traz `containerId`, `teamCode`, `status` (`delivered`/`overdue`/`pending`), `deliveredAt`, `late`; `teams[].canEdit`; `indicators` = `{total, byMilestone[], byTeam[]}` com `total`, `delivered`, `late`, `overdue`, `pending` |
| `POST …/deliverables` | `admin`, `lead`; `team_lead` na sua equipe | corpo `{containerId, title, teamId, milestone?, dueDate?, responsible?, targetState}`; 201 |
| `PUT …/deliverables/{deliverableId}` | idem (e na equipe de destino) | os mesmos campos |
| `DELETE …/deliverables/{deliverableId}` | idem | `{deleted: true}` |
| `GET …/deliverables/export?format=csv|xlsx&team=` | participante (menos leitor) | arquivo para download; `team` = código (TIDP), vazio = o que o usuário vê (MIDP); 404 para equipe fora do alcance |
| `POST …/deliverables/import` | quem edita alguma equipe | corpo `{format: csv|xlsx, content, dryRun}` (`content` em base64 para XLSX); devolve `{dryRun, applied, created, updated, unchanged, errors, rows: [{line, action, containerId, targetState, messages[]}]}`; tudo ou nada |

## Troca de metadados (etapa 5.9)

Rotas internas, fora do OCS, com sessão e CSRF. Não participante: **403**; importação por quem não é administrador: **403**; obra encerrada: **409**; formato desconhecido, arquivo ilegível, sem a coluna do ID ou sem coluna editável: **400**; corpo da importação maior que 6 MB: **413**. Ver `docs/metadata-exchange.md`.

| Rota | Papel | Observação |
|---|---|---|
| `GET …/metadata/export?format=csv|xlsx` | participante | arquivo para download (`<OBRA>-registry.csv|xlsx`) com os contêineres que o usuário vê; códigos e cabeçalhos no idioma dos documentos da obra |
| `POST …/metadata/import` | `admin` | corpo `{format: csv|xlsx, content, dryRun}` (`content` em base64 para XLSX; `dryRun` padrão `true`); devolve `{dryRun, applied, changed, unchanged, errors, rows: [{line, action: update|unchanged|error, containerId, changes: [{field, from, to}], messages[]}]}`; tudo ou nada |

## Auditoria encadeada (etapa 5.10)

Rotas internas, fora do OCS, com sessão e CSRF. Todas **só para o administrador da obra** (outros papéis e não participantes: **403**; obra inexistente: **404**). Ver `docs/audit-chain.md`.

| Rota | Limite | Observação |
|---|---|---|
| `GET …/audit/verify` | 30/h | `{ok, entries, unsealed, head, problemCount, problems: [{seq, code, message}]}` (no máximo 20 problemas) |
| `GET …/integrity` | — | administrador da obra; `{checked: false}` se nunca verificada, senão `{checked, at, full, ok, files, hashed, deferred, incomplete, problemCount, problems: [{code, message}]}` (no máximo 100 problemas; códigos `missing`, `size_mismatch`, `hash_mismatch`, `no_record`, `misplaced`, `orphan`, `folder_missing`). O detalhe do contêiner (`GET …/containers/{id}`) traz `integrityWarning` (só para o administrador). |
| `GET …/audit/export` | 10/h | JSON `bimcde-audit-trail` para download (`<OBRA>-audit-trail.json`); **409** se a trilha já falha na conferência, **413** acima de 50 000 registros; grava `audit.exported` |
| `GET …/members/{memberId}/report?format=json\|csv` | 60/h | relatório de participação (`member`, `activityAvailable`, `activity`, `readsRecorded`, `reads`, `received`, `entries`); **400** formato desconhecido, **404** participação de outra obra; grava `member.report_exported` |

## Configuração inicial (`/setup`)
Rotas internas, fora do OCS (`/index.php/apps/bimcde/api/v1/setup…`), com sessão e CSRF. **Só para administradores do Nextcloud**: qualquer outro usuário recebe **403** (as rotas não têm `NoAdminRequired`). Alimentam a faixa de configuração da página inicial e a aba de configuração; ver [ADR-009](adr/ADR-009-instalacao-assistida.md) e o [guia do administrador](admin-guide/pt_BR/configuracao.md).

As rotas que **alteram** algo exigem a **confirmação de senha** do Nextcloud (`PasswordConfirmationRequired`): sem ela, a resposta é **403** e a interface abre o diálogo de senha e repete a chamada (`src/services/setup.ts`). Todas têm limite de 60 chamadas por hora por usuário e gravam na auditoria do app (`actor` = quem chamou).

| Rota | Corpo | Resposta |
|---|---|---|
| `GET /setup` | — | situação atual (abaixo) |
| `POST /setup/service-account` | `{adopt?: bool}` | cria a conta de serviço (padrão `cde`) se não existir e a protege (sem senha utilizável, sem login). Se a conta **já existe** e não foi criada pelo app, só a protege com `adopt: true` (tira a senha e bloqueia o login: use só se ela é, de fato, a conta de serviço); sem isso → **400**. Conta já protegida: nada a fazer. Devolve a situação atual |
| `POST /setup/service-account/alternative` | — | plano B: a conta configurada existe e não é do app; cria, protege e passa a usar a primeira conta livre entre `<uid>-bim`, `<uid>-bim-2`… (até 20), sem tocar na existente. **400** se a conta não existe ou já é a do app; **409** se alguma obra guarda arquivos nela; **500** se não há uid livre. Devolve a situação atual |
| `POST /setup/service-account/existing` | — | desfaz o plano B: volta a usar a conta original e a protege (tira a senha e bloqueia o login). **400** sem plano B; **409** se alguma obra já guarda arquivos na conta alternativa; **404** se a original não existe mais. Devolve a situação atual |
| `PUT /setup/creators` | `{groups: string[]}` | grupos que podem criar obras; lista vazia = só administradores. Item que não é texto ou grupo que não existe → **400**. Devolve a situação atual |
| `POST /setup/retention` | — | aplica a retenção recomendada (`90, 365`) de lixeira e versões do Nextcloud. Devolve a situação atual |
| `GET /setup/groups?search=` | — | `{groups: [{id, name}]}` (no máximo 20), para o seletor de grupos |

**Situação (`GET /setup` e respostas das outras rotas):**

```json
{
  "ready": false,
  "serviceAccount": {"uid": "cde", "state": "todo", "detail": "…", "canCreate": true, "canAdopt": false, "canUseAlternative": false, "fallbackFrom": null, "canUseExisting": false},
  "creators": {"state": "info", "groups": [{"id": "bim-gestores", "name": "BIM — gestores"}]},
  "retention": {"state": "attention", "values": {"trashbin_retention_obligation": "auto", "versions_retention_obligation": "auto"}, "recommended": "90, 365", "writable": true}
}
```

`state` de cada item: `ok` (nada a fazer), `todo` (falta fazer e o app consegue), `attention` (precisa de uma decisão do administrador) ou `info` (só informação). `ready` é verdadeiro quando a conta de serviço e a retenção estão `ok`. Erros: `{"message": "…"}` traduzido, com **404** (não encontrado), **409** (conflito), **500** (falha) ou **400** (demais casos).
