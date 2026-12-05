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
| `bimcde:member:remove <obra> <usuário\|group:<grupo>> [--role=…] [--team=…] [--reason=…]` | Encerra a participação. O registro é mantido e os acessos que só ela dava são retirados. Se houver mais de uma participação, escolha qual com `--role` e `--team`. |

A conta de serviço e os grupos `bimcde-*` não podem ser participantes.

## Diagnóstico de permissões

`bimcde:access:check <usuário> <obra> [<caminho>] [--json]` explica o que o usuário pode fazer num caminho dentro da pasta da obra (por exemplo, `Obra/01_COMPARTILHADO/ELE` ou `WIP/ARQ`). A saída mostra:
- os papéis do usuário na obra, inclusive os recebidos por grupo;
- os grupos gerenciados da obra em que o usuário está;
- os compartilhamentos nativos (camada 1) que cobrem o caminho e se o usuário está no grupo de cada um;
- a **permissão efetiva**, que vem do próprio Nextcloud, e o caminho onde o usuário vê o item;
- o resultado das regras finas (camada 2). Elas ficam inativas até a etapa 1.6 e só valem para obras legadas.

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
   - Cada pasta do mapa vira uma equipe, com escrita só para ela. Sem `--map`, as subpastas com nome de código de equipe (ex.: `ARQ`, `ELE`) são usadas. Essas regras passam a valer com a máscara de permissões (etapa 1.6).
   - Depois do registro, adicione as pessoas com `bimcde:member:add`. Equipes de obras legadas vêm só do mapa: `team:add` é recusado.
2. **Migrar** para a estrutura ISO: `bimcde:project:migrate-legacy <legada> <obra ISO> [--execute] [--report=arquivo.csv]`.
   - Crie antes a obra ISO (`project:create`) e as equipes que faltarem (`team:add`). A obra precisa ter todas as equipes do mapa.
   - Cada arquivo das pastas das equipes é **copiado** para `Obra/01_COMPARTILHADO/<EQUIPE>/…`, e o sha256 é conferido na origem e no destino. A origem nunca é alterada.
   - Sem `--execute`, o comando só lista o que faria. Rodar de novo não duplica nada: destino igual fica como `identical`, e destino diferente vira `conflict`, que nunca é sobrescrito (saída 1).
   - Arquivos fora das pastas das equipes (`unmapped`) não são copiados. Copie-os à mão para Referência ou Gestão, se for o caso.
   - O relatório CSV traz status, equipe, origem, destino, tamanho, sha256, estado (`shared`) e revisão (`1`, que aparece como C01 em pt_BR e S01 em en).
   - Só o conteúdo atual é copiado, sem as versões antigas do Nextcloud.

Para conferir a cópia pelo disco, sem depender do app: `dev/tools/compare-trees.py <origem> <destino> …` (no diretório de dados, como o usuário do servidor web).
