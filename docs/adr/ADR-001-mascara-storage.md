# ADR-001 — Máscara de permissões no storage (camada 2)

- **Status:** **aceito** — aprovado pelo usuário em 2026-12-04 (etapa 0.9)
- **Nível:** N3
- **Evidências:** branch `spike/mask` (não mergeada), relatório [`docs/test-reports/0.9.md`](../test-reports/0.9.md) e pesquisa [`nc35-storage-wrappers.md`](../research/nc35-storage-wrappers.md)

## Contexto
O app precisa de permissões por disciplina. O caso típico: o eletricista lê a obra inteira e edita só a pasta `ELE`.

Para obras novas, a **camada 1** resolve isso com compartilhamentos nativos de grupo sobre uma estrutura ISO: o WIP de cada equipe fica fora da árvore compartilhada (plano, fase 1). Essa camada não usa API privada e é *fail-safe*.

Para obras **legadas**, a situação é outra: uma pasta única compartilhada com todos com edição, que é o cenário atual em produção. Ali os nativos não bastam, porque o NC não tem ACL por subpasta sem o Group Folders, e o Group Folders foi descartado pelo usuário. A **camada 2** propõe um *storage wrapper* que só **retira** permissões dentro de um compartilhamento, conforme o caminho e o papel do usuário.

O spike validou essa ideia no NC 35.0.3. Regra fixa testada: `ele1`, no share `cde:/Obras/Obra Legada`, só pode escrever dentro de `ELE/`; a pasta `ELE` não pode ser excluída nem renomeada.

## Opções consideradas
1. **Só a camada 1.** O modo legado vira "somente leitura para todos, exceto o dono", e a migração para a estrutura ISO passa a ser obrigatória.
2. **Camada 1 + camada 2 restrita ao modo legado e a regras finas opcionais.** Wrapper registrado via `BeforeFileSystemSetupEvent` (OCP) com prioridade 0, estendendo `OC\Files\Storage\Wrapper\Wrapper` (privada).
3. **Group Folders com ACL.** Descartada pelo usuário (perda de arquivos no passado).
4. **Listeners de evento que bloqueiam a escrita** (`BeforeNode*Event` + `AbortedEventException`). Não cobrem as permissões exibidas (PROPFIND/UI/cliente de sync), não cobrem `writeStream` nem cópias entre storages e geram erros 500 em vez de 403. Descartada como mecanismo principal.

## Resultado da matriz (resumo; detalhes em `docs/test-reports/0.9.md`)

| # | Verificação | Resultado |
|---|---|---|
| 1 | PROPFIND `ARQ/` como ele1 | ✅ `SG` (sem W/C/K/D/N/V); `ELE` = `SGCK` |
| 2–3 | PUT novo e sobrescrita em `ARQ/` | ✅ 403; sha256 intacto |
| 4 | DELETE em `ARQ/` | ✅ 403; **não** aparece na lixeira de ninguém (a prioridade 0 fica fora da lixeira) |
| 5–6 | MOVE/COPY ARQ↔ELE e home↔share | ✅ 403; origem e destino intactos |
| 7 | MKCOL em `ARQ/` e na raiz | ✅ 403 |
| 8 | Trabalho dentro de `ELE/` | ✅ PUT/MOVE/COPY/DELETE ok; `ELE` em si não pode ser excluída nem renomeada |
| 9 | Upload em chunks (v2) para `ARQ/` | ✅ MOVE final 403, sem arquivo parcial; controle de 6 MB em `ELE/` ok |
| 10 | Link com edição | ✅ 403 ("mais permissões do que possui"); link **somente leitura** é permitido se o share de origem tiver SHARE |
| 11 | `nextcloudcmd` 3.11 | ✅ arquivos locais ficam somente leitura; edição restaurada com *conflicted copy* local; arquivo apagado é restaurado; arquivo novo não sobe; servidor intacto |
| 12 | UI do Files | ✅ `ARQ` sem "Novo" e sem renomear/mover/excluir; `ELE` completo |
| 13–14 | Dono e outro membro | ✅ sem máscara |
| 15 | Restaurar versão em `ARQ/` | ✅ negado; conteúdo intacto |
| 16 | `files:scan --all` / `files:cleanup` | ✅ 0 erros, 0 órfãos; o filecache guarda as permissões **sem** máscara (31) |
| 17 | Desempenho (PROPFIND Depth 1, 500 itens, mediana de 10, 3 rodadas) | ✅ overhead entre −4,8% e +4,7% (ruído; limite 15%) |
| 18 | App desabilitado | ✅ como previsto: **fail-open** (volta a `SGDNVCK`); dados intactos; reabilitar restaura a máscara |
| 19 | Conta dona desativada | ⚠ os shares **somem** para os membros (404) com `hide_disabled_user_shares` ausente ou `yes`; continuam visíveis só com `no` (global) |
| 20 | Excluir ou transferir a conta dona | 📄 não executado (política: nunca excluir a conta de serviço). Pela pesquisa (`nc35-user-deletion.md`), a exclusão apaga todos os arquivos; tratado pela trava da 1.10 |
| 21 | Edição concorrente | ✅ `If-Match` com etag velho → 412, nada se perde; o cliente de sync gera *conflicted copy* |
| extra | Sonda direta no storage (sem DAV/View) | ✅ 16/16 operações negadas pelo próprio wrapper, incluindo `writeStream`, `copyFromStorage` e `moveFromStorage` |

**Critério go/no-go do plano:** GO se 1–16 e 18 passarem e o 17 ficar ≤ 15%; NO-GO se 2–6, 9 ou 11 mostrarem perda ou alteração de dados. → **GO.** Nenhum teste mostrou perda ou alteração de dados.

## Achados que mudam o desenho
1. **Duas linhas de defesa.** Nos testes WebDAV, as negações aconteceram antes de chegar ao wrapper: DAV, View e o gerenciador de shares já leem as permissões mascaradas (via `getCache`/`getMetaData`/`getDirectoryContent`). O wrapper é a segunda linha e funciona sozinho (sonda direta). Por isso a 1.6 precisa manter as duas coerentes.
2. **Coerência evita 500.** Uma `ForbiddenException` lançada dentro do `Node::setName` (rename via DAV) **não** vira 403, vira 500, embora a operação fique bloqueada do mesmo jeito. Basta a camada DAV ver as permissões certas. Em pastas, UPDATE significa renomear, então pastas estruturais ficam com `READ|SHARE|CREATE`.
3. **Reshares e links:** as permissões são fixadas **na criação**. O acesso por link passa pelo storage do dono, não pela montagem mascarada. Se a regra endurecer depois, links e reshares existentes **não** são rebaixados. A 1.6 deve, no modo legado, **retirar SHARE** por padrão (sem reshare) ou rebaixar e revogar reshares quando uma regra mudar.
4. **Propagação de regras:** o AppConfig tem cache local de 3 s por processo. A 1.6 vai guardar as regras em tabela própria com cache distribuído e invalidação por evento, como já prevê o plano. Uma mudança de regra pode levar alguns segundos para valer em todos os workers.
5. **Conta dona não pode ser desativada** (teste 19). As alternativas para a 1.9 são:
   - (a) manter `cde` ativa, com senha aleatória descartada, sem app passwords e login bloqueado por listener (`BeforeUserLoggedInEvent`);
   - (b) desativar `cde` e fixar `files_sharing hide_disabled_user_shares=no`, o que é **global** e mantém visíveis os shares de qualquer usuário desativado.
   Recomendação: (a).
6. **Raiz do share para o destinatário:** aparece com `D`/`N`, que é o comportamento nativo de "sair do compartilhamento" ou mover o ponto de montagem. Isso não apaga dados do dono e não é afetado pela máscara.

## Decisão
**Opção 2:** a camada 2 é aprovada como **complemento** e fica restrita a:
- obras em **modo legado** (transitório; a migração para a estrutura ISO continua recomendada);
- regras finas opcionais dentro do WIP.

A **camada 1** (shares nativos) continua sendo o modelo principal.

Condições para a implementação definitiva (etapa 1.6):
- API privada (`OC\Files\Storage\Wrapper\Wrapper`, `OC\Files\Cache\Wrapper\CacheWrapper`) **apenas** em `lib/Storage/` (checado por `dev/tools/check-private-api.sh` e Psalm).
- Registro via evento público `BeforeFileSystemSetupEvent::addStorageWrapper(…, 0)`, sem depender do 3º argumento (`IMountPoint`).
- A matriz do spike vira suíte permanente no `integration.yml`, mais os casos novos da 1.6: renomear a raiz do share, dois papéis, grupo aninhado, remoção de membro durante a sessão e reshare/link após endurecer a regra.
- O modo legado retira SHARE por padrão (achado 3).
- Pastas estruturais sem UPDATE (achado 2); as negações lançam `ForbiddenException` com mensagem traduzida.

## Consequências
- **Fail-open (R-11):** com o app desabilitado (inclusive pelo upgrade do NC com `max-version=35`), os membros das obras legadas voltam a ter a permissão do share, ou seja, edição total. Mitigações: guia de upgrade (atualizar o app **antes** do NC), setup check e aviso na UI do modo legado. A migração para ISO elimina o risco.
- **Manutenção:** a cada major do NC, rodar a matriz na beta e ajustar o wrapper (a classe base é privada). Custo estimado: baixo a médio, porque o `DirPermissionsMask` do core (NC 35) segue o mesmo padrão.
- **Desempenho:** sem impacto mensurável no PROPFIND.
- **Escopo do usuário:** o caso "o elétrico vê tudo e edita só a pasta dele" é atendido nas obras legadas sem migrar arquivos.

## Aprovação (2026-12-04)
- [x] Usuário aprova a **Opção 2** (camada 2 restrita ao modo legado + regras finas) e o risco *fail-open* (R-11).
- [x] Usuário escolhe a proteção da conta dona para a 1.9: **(a)** conta ativa com login bloqueado (recomendado) ou **(b)** conta desativada + `hide_disabled_user_shares=no` global.

**Escolhas do usuário:** Opção 2 (com o risco *fail-open* R-11 aceito) e proteção **(a)**: a conta dona fica ativa, com senha aleatória descartada, sem app passwords e com o login bloqueado. Nunca usar `user:disable` na conta de serviço.

## Adendo — implementação definitiva (etapa 1.6, 2026-12-05)
Decisões de implementação tomadas na 1.6 (N3), dentro da Opção 2 aprovada. A matriz e as medições estão em `docs/test-reports/1.6.md`; o algoritmo, em `docs/permissions.md`.

1. **Liga/desliga explícito por obra.** A máscara vale só para obras `mode=legacy` com `settings.mask = true`, ligada por `occ bimcde:project:mask <CÓDIGO> --enable`. O `import-legacy` deixa a máscara **desligada**: o administrador primeiro cadastra as participações e confere com `bimcde:access:check`, porque, ao ligar, quem recebe o share sem participação fica só com leitura. Ao ligar, o comando lista os shares que a máscara não alcança (links públicos, e-mail, federados e reshares; achado 3), para revisão manual. Obras ISO recusam a máscara.
2. **Pasta da obra pelo fileid.** O resolvedor localiza a pasta da obra na home do dono pelo `root_fileid` gravado, e não pelo caminho. Renomear a pasta da obra, ou a pasta compartilhada que a contém, não desliga a máscara.
3. **Share acima da obra.** Se o share é uma pasta que **contém** a obra (ex.: `Obras/`), os caminhos dentro da obra são mascarados, e as pastas entre a raiz do share e a obra ficam `READ|CREATE`: não podem ser renomeadas, apagadas nem compartilhadas. Sem isso, renomear ou mover uma dessas pastas tiraria a obra do alcance das regras.
4. **SHARE sempre retirado** dentro da obra mascarada (achado 3): sem reshare e sem link criado a partir da montagem mascarada.
5. **Obra encerrada:** continua mascarada e fica somente leitura para todos.
6. **Fail-closed:** se o cálculo da máscara falhar (pasta de origem não encontrada, erro de banco), a montagem inteira fica só leitura, e o erro vai para o log. O *fail-open* do R-11 continua valendo só para o app desabilitado.
7. **Sem cache distribuído** (desvio do plano, que previa o cache `bimcde-mounts` invalidado por evento). Obras, regras e participações são lidas do banco a cada requisição, preguiçosamente, só quando uma montagem de share de um dono com obra mascarada é usada. Motivos:
   - o APCu do `occ` (CLI) é separado do APCu do Apache, então uma regra alterada pelo `occ` não invalidaria o cache do servidor web;
   - cada janela de cache desatualizado é uma janela de *fail-open* (uma participação encerrada continuaria escrevendo);
   - o custo medido é desprezível: PROPFIND Depth 1 com 500 itens ficou entre −2,6% e +4,0% (teste #17, mediana de 10).
   Com isso, uma regra nova ou uma participação encerrada vale **na requisição seguinte**, em todos os servidores. Reavaliar na 7.1 (massa grande).
8. **Upload pelo WebDAV:** o PUT grava `<nome>.ocTransferId<n>.part` e renomeia para o nome final. Como no `PermissionsMask` do core, renomear o arquivo parcial para a mesma pasta exige só poder escrever o destino (não DELETE na origem), e apagar um `.part` exige só CREATE na pasta.
9. **Regras:** guardadas em `bimcde_acl_rules` (sujeitos `team:<EQ>`, `role:<papel>` e `role:<papel>@team:<EQ>`), editadas por `occ bimcde:acl:set|list`. Os bits aceitos são ler, alterar, criar e excluir; ler é sempre mantido.
10. **Stubs do Psalm:** as classes privadas usadas (`Wrapper`, `CacheWrapper`) ganham stubs gerados do código do NC 35 por `dev/tools/gen-psalm-stubs.py` (`tests/stubs/oc-private.php`), para o Psalm checar `lib/Storage/` sem carregar o servidor.

Fica para depois: a edição das regras pela UI (1.7) e o setup check do R-11 (1.9).
