# Comandos `occ`

Todos os comandos rodam como o usuário do servidor web, por exemplo `sudo -u www-data php occ bimcde:project:list`.
Os textos de ajuda seguem o idioma padrão do servidor (`default_language`). O código de saída é `0` em caso de sucesso e `1` em caso de erro.
As ações gravadas na auditoria da obra aparecem com o ator `occ`.

## Obras e equipes

| Comando | O que faz |
|---|---|
| `bimcde:project:create <CÓDIGO> <nome> [--template=iso-ptbr\|iso-en] [--description=…]` | Cria a obra: pastas na conta de serviço, grupos `bimcde-<id>-*` e compartilhamentos nativos. Se algo falhar, tudo é desfeito. |
| `bimcde:project:list [--json]` | Lista as obras, com equipes e número de participações ativas. |
| `bimcde:team:add <obra> <EQUIPE> <nome> [--organization=…]` | Cria uma equipe de tarefa: pasta no WIP, subpastas por área, grupo e compartilhamento do WIP. |

## Participações

| Comando | O que faz |
|---|---|
| `bimcde:member:add <obra> <usuário\|group:<grupo>> <papel> [--team=EQUIPE]` | Adiciona uma participação. Papéis: `admin`, `appointing`, `lead`, `team_lead`, `team_member`, `reader`. Os dois papéis de equipe exigem `--team`. |
| `bimcde:member:list <obra> [--all]` | Lista as participações. Com `--all`, inclui as encerradas, com data e motivo. |
| `bimcde:member:remove <obra> <usuário\|group:<grupo>> --reason=… [--role=…] [--team=…]` | Encerra a participação. O registro é mantido e os acessos que só ela dava são retirados. Se houver mais de uma participação, escolha qual com `--role` e `--team`. `--reason` é **obrigatório**, e a última participação `admin` da obra não pode ser encerrada (adicione outro administrador antes). |

A conta de serviço e os grupos `bimcde-*` não podem ser participantes.

## Diagnóstico de permissões

`bimcde:access:check <usuário> <obra> [<caminho>] [--json]` explica o que o usuário pode fazer num caminho dentro da pasta da obra (por exemplo, `Obra/01_COMPARTILHADO/ELE` ou `WIP/ARQ`). A saída mostra:
- os papéis do usuário na obra, inclusive os recebidos por grupo;
- os grupos gerenciados da obra em que o usuário está;
- os compartilhamentos nativos (camada 1) que cobrem o caminho e se o usuário está no grupo de cada um;
- a **permissão efetiva**, que vem do próprio Nextcloud, e o caminho onde o usuário vê o item;
- o resultado das regras finas (camada 2). Só valem para obras legadas com a máscara ligada (ver "Máscara de permissões"); a saída diz se a máscara está ativa.

As letras seguem o WebDAV: `G` ler, `C`/`K` criar, `W`/`N`/`V` alterar ou renomear, `D` excluir, `R` compartilhar.

## Reparo

`bimcde:repair [<obra>] [--dry-run] [--fix-mounts]` compara cada obra ISO ativa (ou só a informada) com o banco do app e corrige:
1. pastas estruturais ausentes, recriadas vazias. Se a pasta da obra inteira sumiu, nada é recriado: restaure-a da lixeira ou de um backup;
2. grupos gerenciados ausentes;
3. compartilhamentos ausentes ou com permissões alteradas. Um compartilhamento que aponta para outra pasta só gera aviso;
4. membros dos grupos. As participações gravadas são a fonte da verdade, então quem foi adicionado ou removido por fora volta ao estado esperado;
5. montagens que um membro moveu ou renomeou: só gera aviso. Com `--fix-mounts`, elas voltam para `/CDE/<CÓDIGO> – <área>`.

O reparo nunca apaga arquivos. Use `--dry-run` antes: ele mostra o que seria feito sem alterar nada. As correções aplicadas ficam na auditoria da obra (`project.repaired`).

## Obras legadas (estrutura antiga)

Para pastas de obra que já existem e são compartilhadas com todos, há dois passos independentes (ADR-004):

1. **Registrar**: `bimcde:project:import-legacy <dono> <caminho> <CÓDIGO> [--name=…] [--map PASTA=EQUIPE,…] [--dry-run]`.
   - Não move, não renomeia e não compartilha nada. Os acessos continuam os do compartilhamento existente.
   - Cada pasta do mapa vira uma equipe, com escrita só para ela. Sem `--map`, as subpastas com nome de código de equipe (ex.: `ARQ`, `ELE`) são usadas. Essas regras passam a valer quando a máscara é ligada (abaixo).
   - Depois do registro, adicione as pessoas com `bimcde:member:add`. Equipes de obras legadas vêm só do mapa: `team:add` é recusado.
2. **Migrar** para a estrutura ISO: `bimcde:project:migrate-legacy <legada> <obra ISO> [--execute] [--report=arquivo.csv]`.
   - Crie antes a obra ISO (`project:create`) e as equipes que faltarem (`team:add`). A obra precisa ter todas as equipes do mapa.
   - Cada arquivo das pastas das equipes é **copiado** para `Obra/01_COMPARTILHADO/<EQUIPE>/…`, e o sha256 é conferido na origem e no destino. A origem nunca é alterada.
   - Sem `--execute`, o comando só lista o que faria. Rodar de novo não duplica nada: destino igual fica como `identical`, e destino diferente vira `conflict`, que nunca é sobrescrito (saída 1).
   - Arquivos fora das pastas das equipes (`unmapped`) não são copiados. Copie-os à mão para Referência ou Gestão, se for o caso.
   - O relatório CSV traz status, equipe, origem, destino, tamanho, sha256, estado (`shared`) e revisão (`1`, que aparece como C01 em pt_BR e S01 em en).
   - Só o conteúdo atual é copiado, sem as versões antigas do Nextcloud.

Para conferir a cópia pelo disco, sem depender do app: `dev/tools/compare-trees.py <origem> <destino> …` (no diretório de dados, como o usuário do servidor web).

## Máscara de permissões (obras legadas)

Numa obra legada, o compartilhamento existente dá edição a todos. A máscara restringe, dentro dele, o que cada pessoa pode fazer, conforme as regras da obra. Algoritmo e exemplos em [`docs/permissions.md`](../../permissions.md).

| Comando | O que faz |
|---|---|
| `bimcde:project:mask <CÓDIGO>` | Mostra se a máscara está ligada, quantas participações ativas há e os compartilhamentos que ela não alcança. |
| `bimcde:project:mask <CÓDIGO> --enable` | Liga a máscara. Vale a partir da próxima requisição, em todos os servidores. |
| `bimcde:project:mask <CÓDIGO> --disable` | Desliga: voltam a valer as permissões dos compartilhamentos. |
| `bimcde:acl:list <CÓDIGO> [--json]` | Lista as regras (sujeito, caminho, permissões). |
| `bimcde:acl:set <CÓDIGO> <sujeito> <caminho> <permissões>` | Cria ou substitui uma regra. Sujeito: `team:<EQUIPE>`, `role:<papel>` ou `role:<papel>@team:<EQUIPE>`. Caminho relativo à pasta da obra (`/` = a pasta da obra). Permissões: letras `r` (ler), `w` (alterar), `c` (criar), `d` (excluir), ou as palavras `read` e `work` (= `rwcd`). Ler é sempre mantido. |
| `bimcde:acl:set <CÓDIGO> <sujeito> <caminho> --remove` | Remove a regra. |

Antes de ligar:
1. cadastre **todas** as participações (`member:add`). Quem recebe o compartilhamento sem participar da obra fica só com leitura;
2. confira com `bimcde:access:check <usuário> <CÓDIGO> <caminho>`: a linha da camada 2 mostra o que a regra dará;
3. ao ligar, o comando lista links públicos, compartilhamentos por e-mail, federados e recompartilhamentos da pasta. A máscara **não** os alcança: eles mantêm as permissões que tinham. Revise-os e apague os que não devem continuar.

Com a máscara ligada:
- sem regra, um caminho é somente leitura; vale a regra de prefixo mais longo; o resultado de várias participações é a soma;
- as pastas das equipes e a raiz da obra não podem ser renomeadas nem excluídas;
- ninguém (exceto o dono) recompartilha nem cria link dentro da obra;
- a obra encerrada fica somente leitura para todos;
- se o compartilhamento for de uma pasta **acima** da obra, as pastas entre ela e a obra também ficam travadas (sem renomear, excluir nem compartilhar);
- renomear ou mover a pasta da obra não desliga a máscara.

> **Atenção (R-11):** a máscara depende do app. Com o app desabilitado (inclusive quando uma atualização do Nextcloud o desabilita), os compartilhamentos voltam a dar edição total. Atualize o app **antes** do Nextcloud e prefira migrar a obra para a estrutura ISO.

## Configuração inicial

| Comando | O que faz |
|---|---|
| `bimcde:setup [--creators=<grupo>[,<grupo>]] [--retention] [--adopt-account \| --alternative-account \| --use-existing-account]` | Mostra a situação da configuração inicial e cria e protege a conta de serviço **se ela não existir**. `--creators` define os grupos que criam obras (substitui a lista), `--retention` troca a retenção insegura da lixeira e das versões por `90, 365` e `--adopt-account` protege uma conta de serviço que já existe (remove a senha e bloqueia o login). Se a conta pertence a uma pessoa, `--alternative-account` cria, protege e passa a usar outra (`cde-bim`, `cde-bim-2`…) sem tocar na existente; `--use-existing-account` desfaz isso e adota a original. As duas só valem enquanto nenhuma obra tiver arquivos na conta em uso. Pode ser repetido. A mesma tela existe em Administração › CDE BIM. |

## Conta de serviço protegida

O procedimento e o que ele cobre estão em [`conta-dona.md`](conta-dona.md).

| Comando | O que faz |
|---|---|
| `bimcde:service-account:harden [--account=<usuário>]` | Protege a conta de serviço (padrão `cde`): senha aleatória descartada, e-mail removido, tokens revogados e login bloqueado. A conta continua ativa. Pode ser repetido. |

## Obra sensível

Numa obra sensível, não há links públicos, compartilhamento por e-mail, federado, nem por Teams, Talk ou Deck dentro da pasta da obra. Veja [`conta-dona.md`](conta-dona.md).

| Comando | O que faz |
|---|---|
| `bimcde:project:sensitive <CÓDIGO>` | Mostra se o modo sensível está ligado. |
| `bimcde:project:sensitive <CÓDIGO> --enable` | Liga o modo. Lista os compartilhamentos externos que já existem, sem removê-los. |
| `bimcde:project:sensitive <CÓDIGO> --disable` | Desliga o modo. |
| `bimcde:project:sensitive <CÓDIGO> --audit-reads` / `--no-audit-reads` | Registra (ou deixa de registrar) as leituras de arquivos da obra na trilha de auditoria. Só em obra sensível; custa uma consulta a cada leitura de arquivo no servidor. |
| `bimcde:audit:verify [<CÓDIGO>] [--file=<caminho>] [--json]` | Confere a cadeia de hashes da trilha de auditoria (todas as cadeias ou uma obra). Com `--file`, confere uma exportação assinada e a compara com o banco. Código de saída `1` se algo falhar. |
| `bimcde:audit:export <CÓDIGO> --output=<caminho>` | Grava a trilha de auditoria assinada de uma obra (JSON, permissão 0600, nunca sobrescreve). Guarde uma cópia fora do servidor. Fica registrado como `audit.exported`. |
| `bimcde:integrity:verify [<CÓDIGO>] [--full] [--grace=<s>] [--json]` | Confere as cópias vigentes de cada contêiner (existência, tamanho e SHA-256 contra as decisões registradas) e procura arquivos órfãos nas áreas controladas. Grava o resultado, audita e avisa os administradores da obra, como o job diário. `--full` lê todos os arquivos (o job diário lê o que mudou mais uma amostra de 10%); arquivos alterados há menos de `--grace` segundos (padrão 1800) ficam para a próxima execução. Sai com `1` se houver problema. Ver [`../../integrity.md`](../../integrity.md). |
| `bimcde:reconcile [<CÓDIGO>] [--since=AAAA-MM-DD[THH:MM]] [--ack] [--json]` | Roda agora a reconciliação que o app agenda sozinho ao ser reativado ou atualizado ([ADR-010](../../adr/ADR-010-reconciliacao.md)): **corrige** as obras ISO como o `repair`, roda a verificação de integridade e, nas obras legadas, lista os arquivos alterados no período sem o app (marcando os de fora das pastas das equipes). `--ack` marca o último resultado como conferido e tira o aviso de Administração › Visão geral. Sai com `1` se houver algo a conferir. |
| `bimcde:consistency:check [<CÓDIGO>] [--json]` | Só leitura: o `bimcde:repair --dry-run` mais existência, tamanho e órfãos dos arquivos, sem ler conteúdo e sem gravar nem notificar nada. Sai com `1` se achar algo. |

## Trava de exclusão e backup

O procedimento e o que a trava cobre estão em [`conta-dona.md`](conta-dona.md), seção 7.

| Comando | O que faz |
|---|---|
| `bimcde:protection:unlock <conta> --reason "<motivo>"` | Passo 1 de 2: prepara a exclusão de uma conta protegida e imprime um código de 12 caracteres. Só o hash do código é guardado. `--reason` é obrigatório e vai para a auditoria (`account.unlock_requested`). |
| `bimcde:protection:confirm <código>` | Passo 2 de 2: confirma o código. A liberação vale por 10 minutos e para **uma** exclusão da conta; qualquer tentativa de exclusão a consome. Liberação de outra conta, expirada ou já usada não vale. |
| `bimcde:backup:mark-verified` | Registra a data de hoje como a do último teste de restauração do backup. O setup check "CDE BIM: backup restoration test" avisa se nunca foi registrado ou se passaram mais de 180 dias. |

Estes comandos só funcionam no terminal do servidor; não há equivalente na interface.
