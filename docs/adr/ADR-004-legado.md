# ADR-004 — Importação e migração de obras legadas

- **Status:** aceito (2026-12-05) pelo agente (N3), sob a autorização geral do usuário para seguir as recomendações do plano; entra na revisão do fim da fase 1
- **Etapa:** 1.4 (parte 2) · **Nível:** N3

## Contexto

Hoje as obras vivem numa pasta de uma conta do Nextcloud, compartilhada com todos os envolvidos e com edição para todos. O plano prevê dois comandos:
- `import-legacy` registra essa pasta como obra **legada** sem mover nada;
- `migrate-legacy` **copia** o conteúdo para a estrutura ISO.

O plano não definia:
1. como o legado é dividido em equipes;
2. para qual obra ISO a migração copia, já que o código da obra legada é único e já está em uso;
3. o que fazer com arquivos fora das pastas das equipes e com destinos que já existem;
4. onde gravar o estado e a revisão (C01), se a tabela de contêineres só chega na 5.1.

## Decisão

### `bimcde:project:import-legacy <dono> <caminho> <CÓDIGO> [--name] [--map PASTA=EQUIPE …] [--dry-run]`
- Registra a obra com `mode=legacy`, `owner_uid=<dono>` e `root_path=<caminho>` (relativo à home do dono). **Não cria pastas, grupos nem shares** e não altera o compartilhamento existente.
- Equipes:
  - com `--map`, cada par liga uma subpasta (caminho relativo à raiz da obra) a um código de equipe;
  - sem `--map`, cada subpasta imediata cujo nome é um código de equipe válido vira uma equipe com o mesmo código, e as demais pastas são listadas como ignoradas.
- Para cada equipe é gravada a regra de camada 2 `team:<id>` → pasta, com permissão de trabalho (`READ|UPDATE|CREATE|DELETE`). O restante da obra fica só leitura, que é o padrão do `PathRuleResolver`. As regras só têm efeito com a máscara (1.6). Até lá, a importação apenas **registra**: os acessos continuam os do share existente.
- O mapa fica em `settings.legacy_map` e define as pastas estruturais da obra legada (raiz + pastas das equipes).
- Recusa:
  - caminho com `..` ou que não é pasta;
  - caminho dentro de outra obra (ISO ou legada) ou que contém outra obra;
  - pasta mapeada inexistente;
  - código de equipe inválido ou repetido;
  - código de obra em uso;
  - mapa vazio.
- Tudo em uma transação de banco, porque só há linhas a gravar. A auditoria registra `project.imported`.
- O GroupSync e o `repair` ignoram obras legadas, que não têm grupos gerenciados.

### `bimcde:project:migrate-legacy <legado> <obra ISO> [--execute] [--report=arquivo.csv]`
- A obra ISO de destino **já existe** (criada com `project:create`) e tem **todas** as equipes do mapa (`team:add`). Assim, a criação continua num único caminho testado, e o administrador revisa nomes e equipes antes de copiar.
- Sem `--execute`, o comando faz uma simulação: lista o que seria copiado e não altera nada.
- Cada arquivo de `<pasta da equipe>/<sub>` é **copiado** para `Obra/<compartilhado>/<EQUIPE>/<sub>` na obra ISO, criando as subpastas que faltam. A origem nunca é movida nem apagada.
- Integridade: o sha256 é calculado em stream na origem e no destino. Se forem diferentes, a cópia recém-criada é apagada (vai para a lixeira da conta de serviço) e o item fica `failed`.
- Reexecução idempotente:
  - destino já existente com o mesmo sha256 → `identical`, sem nova cópia;
  - destino existente com conteúdo diferente → `conflict`, nada é sobrescrito, saída 1.
- Arquivos fora das pastas das equipes → `unmapped`: listados e não copiados.
- O relatório CSV (`status, team, source, target, size, sha256, state, revision`) registra o estado `shared` e a revisão `1` de cada item, em forma neutra de idioma (C01 em pt_BR, S01 em en). Esses dados entram nos metadados de contêiner quando a tabela existir (5.1). Até lá, o CSV e a auditoria (`project.migrated`, com as contagens) são o registro da migração.
- Versões antigas do Nextcloud não são copiadas, só o conteúdo atual. Isso fica documentado.

### `dev/tools/compare-trees.py ORIGEM DESTINO [ORIGEM DESTINO …]`
Compara pares de diretórios do disco por lista de arquivos e sha256 (saída 1 se houver diferença). É usado nos testes e no runbook de migração, para confirmar a cópia sem depender do app.

## Consequências

- O legado continua intacto e editável até o administrador decidir o corte. Tornar a pasta legada somente leitura depois da migração (R-22) é feito pelo administrador no share existente ou, com a máscara (1.6), por regra. Isso é documentado no runbook, não automatizado.
- A migração ocupa o dobro do espaço enquanto as duas cópias existirem (R-06/R-22).
- Arquivos fora das equipes exigem um mapa explícito ou cópia manual para Referência ou Gestão.
