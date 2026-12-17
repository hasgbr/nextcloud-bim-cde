# Permissões

Como o app decide quem lê e quem escreve. São duas camadas (D3, ADR-001):

| Camada | O que é | Onde vale | Com o app desabilitado |
|---|---|---|---|
| 1 — shares nativos | compartilhamentos de grupo do Nextcloud criados pelo app (etapa 1.3) | obras ISO | continua valendo (*fail-safe*) |
| 2 — máscara de storage | um *storage wrapper* que **só retira** bits de um share existente (etapa 1.6) | obras legadas, com a máscara ligada | deixa de valer: volta a permissão do share (*fail-open*, R-11) |

## Camada 1 (obras ISO)
Cada área da obra é uma pasta da conta de serviço compartilhada com um grupo gerenciado (`bimcde-<id>-*`). A composição dos grupos é derivada das participações. A estrutura e a tabela de shares estão em [`architecture.md`](architecture.md#criação-de-obra-e-participações-etapa-13-camada-1). Nada desta camada depende de código do app no caminho de leitura e escrita.

### Matriz editável (ADR-011)
O administrador da obra muda, na aba **Permissões**, o nível de cada papel em Gestão, Compartilhado, Publicado, Arquivado, Referência e no WIP das outras equipes (`none`, `read` ou `write`). Cada célula acima do que os shares fixos já dão vira um share do grupo do papel (`bimcde-<id>-papel-<papel>`) na pasta da área. Como shares só somam:

| Limite | Por quê |
|---|---|
| quem não é leitor sempre lê as áreas de `Obra/` | o share de `Obra/` para `membros` dá essa leitura |
| o leitor sempre lê o Publicado | é a montagem dele |
| o `admin` sempre escreve em Gestão e Referência | não se tranca fora |
| a equipe sempre escreve no próprio WIP | é o que define a equipe de tarefa |

Compartilhado, Publicado, Arquivado e o WIP das outras equipes são **sensíveis**: a interface mostra um alerta e o servidor exige `confirmed=true`. Escrita nessas áreas permite alterar arquivos fora do fluxo de revisão (ISO-06); a verificação de integridade aponta, mas não impede. A escrita concedida aparece na montagem própria da área (ex.: `OBR1 – Gestão`); dentro de `OBR1 – CDE` a mesma pasta segue só leitura.

Exemplo: o administrador dá escrita em Referência ao papel `team_member`. O app cria o grupo `bimcde-7-papel-team_member` (se ainda não existe), coloca nele todos os membros de equipe da obra e compartilha `Obra/04_REFERENCIA` com ele (`READ|UPDATE|CREATE|DELETE`). Voltar ao padrão remove o share e, sem outros shares, o grupo.

## Camada 2 (obras legadas)
Uma obra legada é uma pasta que já existe na home de algum usuário (o "dono") e já está compartilhada com todos, com edição (ADR-004). A máscara restringe o que cada pessoa pode fazer **dentro** desses compartilhamentos, conforme as regras da obra.

```
                     requisição de ele1 (web, WebDAV, cliente de sync, app móvel)
                                         │
                                         ▼
     ┌────────────── sistema de arquivos de ele1 (montado uma vez por requisição) ───────────────┐
     │  BeforeFileSystemSetupEvent → FileSystemSetupListener: para cada montagem de share         │
     │     o dono do share tem obra legada com a máscara ligada?  ── não ──► montagem sem wrapper │
     │                         │ sim                                                              │
     │                         ▼                                                                  │
     │     PermissionMaskWrapper( SharedStorage , MaskPolicy )                                    │
     └────────────────────────────────────────────────────────────────────────────────────────────┘
                                         │ 1ª consulta de permissão (preguiçosa)
                                         ▼
     ProjectMountResolver: na home do dono, acha a origem do share e a pasta de cada obra (fileid),
     calcula a relação (dentro / contém), lê regras (bimcde_acl_rules) e participações de ele1
                                         │
                                         ▼
     MaskPolicy.maskFor(caminho no share) ──► PathRuleResolver.resolve(caminho na obra, sujeitos)
                                         │
                                         ▼
     permissão exibida = permissão do share AND máscara   (nunca acrescenta bits)
```

### Quando a máscara vale
- A obra é `mode=legacy` e a máscara foi ligada com `occ bimcde:project:mask <CÓDIGO> --enable`. O registro (`import-legacy`) a deixa desligada.
- A montagem é um share cujo **dono** é o dono da obra, e quem vê a montagem não é o dono. O dono nunca é mascarado.
- O share tem relação com a pasta da obra (abaixo).

### Relação entre o share e a obra
Os caminhos são relativos à home do dono. A pasta da obra é localizada pelo **fileid** gravado no registro, então renomear ou mover a pasta não desliga a máscara.

| Relação | Exemplo (obra em `Obras/Obra A`) | Efeito |
|---|---|---|
| **dentro** | share de `Obras/Obra A` ou de `Obras/Obra A/ELE` | todos os caminhos do share são caminhos da obra (com o deslocamento, ex.: `ELE/…`) |
| **contém** | share de `Obras` ou da home inteira | caminhos dentro de `Obra A` são mascarados; as pastas **acima** da obra (`Obras` como raiz do share) ficam `READ\|CREATE`; o resto do share não é afetado |
| nenhuma | share de `Outros/` | sem máscara |

As pastas acima da obra ficam sem alterar (renomear), excluir e compartilhar, porque renomear ou mover uma delas tiraria a obra do lugar, e um link criado nelas daria acesso à obra sem passar pela máscara.

### Cálculo para um caminho da obra
1. Sujeitos do usuário, a partir das participações **ativas** (diretas ou pelo grupo do NC): `role:<papel>`, e, com equipe, `team:<EQ>` e `role:<papel>@team:<EQ>`.
2. `PathRuleResolver`: para cada sujeito, a regra de **prefixo mais longo**; o resultado é o OR dos sujeitos; sem regra, `READ`; pastas estruturais (raiz e pastas das equipes) perdem alterar e excluir. Detalhes em [`architecture.md`](architecture.md#algoritmo-do-pathruleresolver).
3. A máscara retira `SHARE` sempre: sem reshare e sem link a partir da montagem mascarada.
4. Obra encerrada: nenhuma regra e nenhum sujeito, ou seja, só leitura para todos.
5. Quem recebe o share mas não participa da obra não tem sujeitos: só leitura.

Exemplo: obra legada com o mapa `ARQ→ARQ, ELE→ELE` (o `import-legacy` grava `team:ARQ ARQ = rwcd` e `team:ELE ELE = rwcd`).

| Caminho | ele1 (equipe ELE) | arq1 (equipe ARQ) | leitor1 (sem participação) |
|---|---|---|---|
| `''` (raiz da obra) | ler | ler | ler |
| `ARQ` (pasta estrutural) | ler | ler, criar | ler |
| `ARQ/modelo.ifc` | ler | ler, alterar, excluir | ler |
| `ELE` | ler, criar | ler | ler |
| `ELE/quadro.txt` | ler, alterar, excluir | ler | ler |

Com `occ bimcde:acl:set <CÓDIGO> team:ELE ARQ/Coordenacao rwc`, o ele1 passa a criar e alterar em `ARQ/Coordenacao` (prefixo mais longo), sem excluir.

### Onde a máscara atua
A mesma máscara é aplicada em dois pontos, que precisam concordar (ADR-001, achados 1 e 2):
1. **Permissões exibidas:** `getPermissions`, `getMetaData`, `getDirectoryContent` e o cache (`MaskedCache::formatCacheEntry`). O WebDAV, a interface web, o cliente de sync e o gerenciador de shares leem daqui e já recusam a operação (403), sem chegar ao storage.
2. **Operações:** `mkdir`, `rmdir`, `unlink`, `touch`, `file_put_contents`, `fopen` em escrita, `writeStream`, `rename`, `copy`, `copyFromStorage` e `moveFromStorage` verificam os bits e lançam `ForbiddenException` com mensagem traduzida. É a segunda linha de defesa, para código que escreve direto no storage.

| Operação | Exige |
|---|---|
| criar arquivo ou pasta | criar, na pasta de destino |
| sobrescrever | alterar, no arquivo |
| excluir | excluir, no item |
| mover ou renomear | alterar e excluir, na origem; criar no destino (ou alterar, se o destino existir) |
| upload WebDAV (`x.ocTransferId<n>.part` → `x`, mesma pasta) | só a escrita do destino; descartar o `.part` exige criar na pasta |

O wrapper é registrado com prioridade 0 (`BeforeFileSystemSetupEvent::addStorageWrapper`), por fora da lixeira e das versões: uma escrita negada não chega a gerar versão nem item de lixeira.

### Propagação
Não há cache entre requisições (adendo do ADR-001). Uma regra nova, uma participação encerrada ou a máscara desligada valem na requisição seguinte, em todos os servidores.

### Falhas
- Se o cálculo falhar (origem do share não encontrada, erro de banco), a montagem inteira fica **só leitura** e o erro vai para o log (`bimcde: máscara não calculada…`).
- Caminho inválido (`..`) → só leitura.
- App desabilitado → a máscara some e vale a permissão do share (R-11). Atualize o app **antes** do Nextcloud.

### O que a máscara não alcança
Links públicos, compartilhamentos por e-mail, federados e reshares feitos **antes** de ligar a máscara mantêm as permissões que tinham, porque o acesso por eles não passa pela montagem mascarada. Ao ligar, `bimcde:project:mask --enable` lista esses compartilhamentos para revisão.

## Diagnóstico
`occ bimcde:access:check <usuário> <CÓDIGO> <caminho>` mostra papéis, shares, o resultado da regra (camada 2), se a máscara está ativa e a permissão efetiva que o Nextcloud calcula para o usuário. `occ bimcde:acl:list <CÓDIGO>` lista as regras.

## Pastas acima de regras restritivas (obras legadas)

Uma regra que não concede todos os bits de alterar, criar e excluir (por exemplo, somente leitura em `ELE/referencia`) faz com que **todas as pastas acima dela** (`ELE`, e assim por diante até a raiz) sejam tratadas como **estruturais**: não podem ser renomeadas, movidas nem excluídas por quem recebe a máscara. Sem isso, renomear a pasta acima faria o caminho novo deixar de casar com a regra e a restrição seria contornada (achado M2 da revisão N3 da fase 1, corrigido em `PathRuleResolver`). Cobertura: `PathRuleResolverTest::testFoldersAboveARestrictiveRuleAreStructural` e `MaskTest::testRestrictiveRuleCannotBeEscapedByRenamingTheParent` (MOVE e DELETE de `ELE/Projeto` retornam 403).

## Obra encerrada (etapa 5.6)
Ao encerrar a obra (`status = closed`), todos os shares nativos e as linhas de `bimcde_shares` passam a `READ`, inclusive para administradores e para a equipe dona do WIP; o `occ bimcde:repair` e a reconciliação respeitam isso (`RepairService::expectedShares` mapeia toda permissão para `READ` enquanto a obra não está ativa). Nenhuma operação do app grava numa obra encerrada (409). Escrita via WebDAV em qualquer área devolve 403 para todos os membros. Ver `docs/archive.md`.
