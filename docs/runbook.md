# Runbook de operação

Procedimentos para o administrador do servidor. Os comandos estão detalhados no [guia do administrador](admin-guide/pt_BR/occ.md).

## Diagnóstico: "o usuário X não consegue ver ou editar Y"

1. `occ bimcde:access:check <usuário> <obra> <caminho>`:
   - **sem papéis**: a pessoa não participa da obra. Adicione com `bimcde:member:add`;
   - **com papel, mas fora do grupo do compartilhamento**: rode `occ bimcde:repair <obra> --dry-run` e depois sem `--dry-run`;
   - **permissão efetiva diferente da esperada**: compare com as permissões do compartilhamento listado. Se forem diferentes, o reparo corrige;
   - **visto pelo usuário num caminho estranho** (ex.: `/Obra`): a montagem está fora do lugar. O reparo avisa; `--fix-mounts` devolve ao padrão.
2. Se o reparo informar **erro** (pasta da obra ausente, arquivo no lugar de uma pasta), não insista: siga "Restauração" abaixo.

## Máscara de permissões (obras legadas)

- **"Não consigo salvar" numa obra legada:** `occ bimcde:access:check <usuário> <obra> <caminho>`. Se a camada 2 diz só leitura, falta participação ou regra (`member:add`, `acl:set`). Uma regra nova vale na requisição seguinte.
- **Log `bimcde: máscara não calculada; montagem tratada como somente leitura`:** o app não achou, na home do dono, a pasta compartilhada ou houve erro de banco. Por segurança, todo o compartilhamento fica só leitura para quem o recebe. Confira se a pasta da obra existe (`bimcde:project:list`) e veja a exceção no log.
- **Log `bimcde: escrita negada pela máscara da obra`** (nível info): escrita barrada pelo wrapper (segunda linha de defesa). Normal em clientes de sync que tentam enviar edições em pastas somente leitura.
- **Emergência — liberar a escrita de todos:** `occ bimcde:project:mask <obra> --disable` (fica na auditoria). Religue com `--enable` depois de corrigir.
- **Antes de atualizar o Nextcloud:** atualize o app primeiro. Se o app for desabilitado, a máscara some e os compartilhamentos voltam a dar edição total (R-11).

## Reparo de rotina

- Depois de restaurar um backup ou de editar grupos à mão: `occ bimcde:repair --dry-run` e, se a lista fizer sentido, `occ bimcde:repair`.
- O reparo nunca apaga arquivos. As correções aplicadas ficam na auditoria (`project.repaired`).

## Restauração

Backup e restauração do banco e dos dados sempre **juntos** (R-09). O procedimento completo entra na etapa 1.10. Até lá, se a pasta de uma obra sumiu da conta de serviço:
1. procure a pasta na lixeira da conta de serviço com `occ trashbin:restore cde --since "<data da perda>" --dry-run` e, conferida a lista, rode de novo sem `--dry-run`. Nunca faça login com essa conta;
2. sem lixeira, restaure do backup;
3. rode `occ bimcde:repair <obra>`.

## Migração de uma obra legada

1. Combine uma janela de corte com a equipe. Durante a cópia, ninguém deve editar a pasta legada; o conteúdo editado depois da cópia não é levado.
2. `occ bimcde:project:import-legacy <dono> "<pasta>" <CÓDIGO> --dry-run`: confira o mapa de equipes. Repita sem `--dry-run`.
3. `occ bimcde:project:create <NOVO> "<nome>"` e `occ bimcde:team:add` para as equipes do mapa que o template não tiver.
4. `occ bimcde:project:migrate-legacy <CÓDIGO> <NOVO>` (simulação). Depois rode com `--execute --report=/caminho/migracao.csv`. A saída 1 indica `conflict` ou `failed`: veja as linhas marcadas.
5. Confira pelo disco: `sudo -u www-data dev/tools/compare-trees.py "<datadir>/<dono>/files/<pasta>/<EQ>" "<datadir>/cde/files/CDE/<NOVO>/Obra/01_COMPARTILHADO/<EQ>" …`.
6. Adicione os membros na obra nova (`member:add`) e avise que os arquivos estão em `/CDE/<NOVO> – CDE`.
7. Deixe a pasta legada **somente leitura**: altere as permissões do compartilhamento existente, ou ligue a máscara e remova as regras das equipes (`bimcde:acl:list` e `bimcde:acl:set … --remove`): sem regra, tudo fica somente leitura. Não a apague antes de um ciclo de backup.
