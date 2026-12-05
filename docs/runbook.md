# Runbook de operação

Procedimentos para o administrador do servidor. Os comandos estão detalhados no [guia do administrador](admin-guide/pt_BR/occ.md).

## Diagnóstico: "o usuário X não consegue ver ou editar Y"

1. `occ bimcde:access:check <usuário> <obra> <caminho>`:
   - **sem papéis**: a pessoa não participa da obra. Adicione com `bimcde:member:add`;
   - **com papel, mas fora do grupo do compartilhamento**: rode `occ bimcde:repair <obra> --dry-run` e depois sem `--dry-run`;
   - **permissão efetiva diferente da esperada**: compare com as permissões do compartilhamento listado. Se forem diferentes, o reparo corrige;
   - **visto pelo usuário num caminho estranho** (ex.: `/Obra`): a montagem está fora do lugar. O reparo avisa; `--fix-mounts` devolve ao padrão.
2. Se o reparo informar **erro** (pasta da obra ausente, arquivo no lugar de uma pasta), não insista: siga "Restauração" abaixo.

## Reparo de rotina

- Depois de restaurar um backup ou de editar grupos à mão: `occ bimcde:repair --dry-run` e, se a lista fizer sentido, `occ bimcde:repair`.
- O reparo nunca apaga arquivos. As correções aplicadas ficam na auditoria (`project.repaired`).

## Restauração

Backup e restauração do banco e dos dados sempre **juntos** (R-09). O procedimento completo entra na etapa 1.10. Até lá, se a pasta de uma obra sumiu da conta de serviço:
1. procure a pasta na lixeira da conta de serviço com `occ trashbin:restore cde --since "<data da perda>" --dry-run` e, conferida a lista, rode de novo sem `--dry-run`. Nunca faça login com essa conta;
2. sem lixeira, restaure do backup;
3. rode `occ bimcde:repair <obra>`.
