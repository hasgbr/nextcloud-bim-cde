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

## Backup e restauração

Backup e restauração do banco e dos dados sempre **juntos** (R-09): banco, diretório de dados e `config.php` no mesmo momento. O procedimento e o que a trava não cobre estão no [guia da conta dona](admin-guide/pt_BR/conta-dona.md), seção 7.4.

- Depois de cada teste de restauração bem-sucedido, registre a data: `sudo -u www-data php occ bimcde:backup:mark-verified`. O setup check avisa se nunca foi registrado ou se o último registro tem mais de 180 dias.
- Antes de atualizar o Nextcloud ou o app, faça o backup e teste a restauração.

## Restauração de uma pasta de obra apagada

Se a pasta de uma obra sumiu da conta de serviço:
1. procure a pasta na lixeira da conta de serviço com `occ trashbin:restore cde --since "<data da perda>" --dry-run` e, conferida a lista, rode de novo sem `--dry-run`. Nunca faça login com essa conta;
2. sem lixeira, restaure do backup;
3. rode `occ bimcde:repair <obra>`.

## Restaurar um item pela lixeira da obra

Quem pode: administrador da obra (vê todo o WIP) ou líder de equipe (vê só a pasta WIP da própria equipe).

1. Abra a obra e a aba **Lixeira da obra**. Localize o item pelo nome, pela pasta, pela data ou por quem excluiu.
2. Só itens da raiz da lixeira são restaurados. Para um arquivo dentro de uma pasta excluída, restaure a pasta.
3. Clique em **Restaurar**. A API responde 202 (pedido na fila); a restauração não é imediata.
4. Aguarde a notificação (sino) do solicitante. Ela chega com sucesso ou com falha.
5. Confira na aba **Auditoria** da obra (administrador): `trash.restore_requested` seguido de `trash.restore_done`, ou de `trash.restore_failed` com o motivo.

Regras: a restauração **nunca sobrescreve**. Se já existe um item com o mesmo nome, o restaurado volta como "nome (restored).ext". Obra encerrada não restaura (409). Não há exclusão definitiva pela interface.

## O que fazer se a restauração não acontece

A restauração roda no cron do sistema, como a conta de serviço. Em modo AJAX ou webcron, o job se reagenda e **não restaura**.

1. Confira o modo de background: `sudo -u www-data php occ config:app:get core backgroundjobs_mode` deve mostrar `cron`. Se não mostrar, rode `sudo -u www-data php occ background:cron`.
2. Confira o crontab do usuário do servidor web: deve existir uma linha que rode o `cron.php` do Nextcloud a cada 5 minutos.
3. Se o pedido ficou sem `trash.restore_done` nem `trash.restore_failed` na auditoria, o job ainda não rodou. Espere um ciclo do cron e confira de novo.
4. Se `trash.restore_failed` aparecer, o motivo está na auditoria. Resolva a causa indicada e, se o item continuar na lixeira da obra, peça a restauração de novo.
5. Obra encerrada não restaura: a restauração depende de a obra estar ativa.

## Destravar a exclusão de uma conta protegida

Só quando a exclusão for uma decisão tomada e registrada. Procedimento completo no [guia da conta dona](admin-guide/pt_BR/conta-dona.md), seção 7.3.

1. `sudo -u www-data php occ bimcde:protection:unlock <conta> --reason "<motivo>"`: anote o código de 12 caracteres.
2. `sudo -u www-data php occ bimcde:protection:confirm <código>`: a liberação vale por 10 minutos e para **uma** exclusão.
3. Faça a exclusão. Qualquer tentativa, com sucesso ou não, consome a liberação.
4. Confira a auditoria: `account.unlock_requested` (motivo), `account.deletion_allowed` (liberação).

A liberação de outra conta, expirada ou já usada não vale. Se a liberação expirar sem uso, refaça os dois passos.

## Migração de uma obra legada

1. Combine uma janela de corte com a equipe. Durante a cópia, ninguém deve editar a pasta legada; o conteúdo editado depois da cópia não é levado.
2. `occ bimcde:project:import-legacy <dono> "<pasta>" <CÓDIGO> --dry-run`: confira o mapa de equipes. Repita sem `--dry-run`.
3. `occ bimcde:project:create <NOVO> "<nome>"` e `occ bimcde:team:add` para as equipes do mapa que o template não tiver.
4. `occ bimcde:project:migrate-legacy <CÓDIGO> <NOVO>` (simulação). Depois rode com `--execute --report=/caminho/migracao.csv`. A saída 1 indica `conflict` ou `failed`: veja as linhas marcadas.
5. Confira pelo disco: `sudo -u www-data dev/tools/compare-trees.py "<datadir>/<dono>/files/<pasta>/<EQ>" "<datadir>/cde/files/CDE/<NOVO>/Obra/01_COMPARTILHADO/<EQ>" …`.
6. Adicione os membros na obra nova (`member:add`) e avise que os arquivos estão em `/CDE/<NOVO> – CDE`.
7. Deixe a pasta legada **somente leitura**: altere as permissões do compartilhamento existente, ou ligue a máscara e remova as regras das equipes (`bimcde:acl:list` e `bimcde:acl:set … --remove`): sem regra, tudo fica somente leitura. Não a apague antes de um ciclo de backup.

## Conta de serviço protegida: o que fazer se o setup check acusar erro

O setup check "CDE BIM: conta de serviço e retenção de dados" (Administração › Visão geral, ou `occ setupchecks`) confere a conta que guarda os arquivos das obras. A lista completa de mensagens e ações está no [guia da conta dona](admin-guide/pt_BR/conta-dona.md), seção 5.

1. **Nunca** faça login com a conta nem a desative ou exclua para "resolver" um erro.
2. Conta sem proteção, sem linha de base ou com login liberado: `occ bimcde:service-account:harden`. O comando pode ser repetido.
3. **Senha alterada ou login depois da proteção:** trate como incidente. Antes de rodar o `harden` de novo, anote a data do último login e a auditoria (`account.login_blocked`, `account.hardened`), porque o comando grava uma nova linha de base.
4. Conta desativada: `occ user:enable cde` e depois o `harden`.
5. Confira com `occ setupchecks` e `occ user:auth-tokens:list cde` (deve estar vazia).

## O app ficou desativado (travamento, atualização do Nextcloud)

Enquanto o app `bimcde` estiver desativado, **a conta de serviço e as donas de obras legadas não estão protegidas contra exclusão**: excluir uma delas apaga os arquivos das obras, e o app não tem como impedir (a trava é um listener do próprio app).

1. **Não exclua usuários** e suspenda limpezas automáticas de contas (User retention, sincronização LDAP que remove contas, scripts) até reativar o app.
2. Ao desativar pela interface ou por `occ app:disable`, o app grava uma mensagem **crítica** no log e `app.disabled` na auditoria global. Uma desativação automática numa atualização do Nextcloud pode não deixar esses registros: confira com `occ app:list --disabled`.
3. Reative assim que a causa estiver resolvida: `occ app:enable bimcde` (com o modo de manutenção ligado e o PHP-FPM reiniciado depois de copiar arquivos do app).
4. Ao reativar, o app agenda sozinho uma **reconciliação** para o próximo cron ([ADR-010](adr/ADR-010-reconciliacao.md)): corrige grupos, compartilhamentos e pastas das obras ISO, roda a verificação de integridade e lista os arquivos alterados nas obras legadas durante o período. Para rodar na hora: `occ bimcde:reconcile`. O resultado aparece em Administração › Visão geral e numa notificação; confira e dispense com `occ bimcde:reconcile --ack`. Rode também `occ bimcde:audit:verify`.

## A verificação da auditoria falha

`occ bimcde:audit:verify` (ou o botão "Verificar integridade") acusa registros. Ele mostra a obra, o número de ordem (`seq`) e o motivo.

1. **Não apague nem edite nada.** Rode `occ bimcde:audit:verify <OBRA> --json` e guarde a saída: ela é a evidência.
2. Motivos: `hash_mismatch` (registro alterado), `gap` (registro apagado antes deste), `prev_mismatch` (movido ou inserido), `wrong_chain`, `head_mismatch` (fim da cadeia apagado ou ponta mexida) e registros sem selo (inseridos por SQL).
3. Compare com a **última exportação guardada fora do servidor**: `occ bimcde:audit:verify <OBRA> --file=<exportação>` diz se o banco tem menos registros ou registros diferentes.
4. Para recuperar os dados originais, restaure o banco do backup anterior à alteração (restaure sempre banco e arquivos juntos) e reconfira. O app **não** conserta a cadeia nem reassina registros; isso seria apagar a evidência.
5. Depois de uma troca do `secret` do Nextcloud, todos os selos falham (`hash_mismatch` desde o primeiro): restaure o segredo anterior.
6. **Linhas fora da cadeia** (`seq` menor que 1 ou cadeia diferente da obra) e **registros sem selo** reprovam a conferência e impedem a exportação. Não há comando que os sele ou apague: é evidência. Investigue quem inseriu e, se a trilha precisa voltar a ser exportável, restaure o banco do backup anterior.
7. Se a causa foi uma alteração legítima feita por SQL, registre o motivo fora do app; a cadeia continuará acusando o ponto, que fica como marco conhecido.

## A verificação de integridade dos arquivos falha

O job diário (ou `occ bimcde:integrity:verify <OBRA>`) acusa arquivos das áreas controladas que não conferem com o registro. Os administradores da obra recebem um aviso, a aba "Auditoria" mostra o cartão "Integridade dos arquivos" e o arquivo afetado ganha um aviso na barra lateral.

1. **Não corrija nada ainda.** Rode `occ bimcde:integrity:verify <OBRA> --full --json` e guarde a saída: é a evidência. Confira também `occ bimcde:audit:verify <OBRA>` (a trilha foi mexida?).
2. Por código:
   - `hash_mismatch` / `size_mismatch`: o conteúdo mudou fora do fluxo. Veja quem e quando: Atividade do arquivo, `data/nextcloud.log` e o `mtime`.
   - `missing`: o arquivo foi apagado, movido ou transferido (`occ files:transfer-ownership` da conta de serviço). Procure na lixeira da conta de serviço e em `03_ARQUIVADO`.
   - `misplaced`: a cópia vigente foi movida para outra pasta (o caminho aparece na mensagem): devolva-a à pasta da equipe na área (compartilhada ou publicada) ou ao `03_ARQUIVADO/<EQ>/<ID>/`, conferindo o SHA-256.
   - `orphan`: alguém (ou algo) colocou um arquivo numa área controlada sem passar pelo fluxo, ou um registro foi apagado do banco.
   - `no_record`: a revisão vigente não tem SHA-256 registrado (registro antigo): não é adulteração, mas não há com o que comparar.
3. Restaurar o arquivo original (a conta de serviço não faz login, então não há "Versões" pela interface):
   1. **lixeira** da conta de serviço, para `missing`: `occ trashbin:restore <conta de serviço>` (veja `--help` para filtrar por nome);
   2. **outra cópia com o mesmo SHA-256**: a cópia compartilhada e a publicada nascem da mesma aprovação; se só uma foi adulterada, a outra (ou a cópia arquivada em `03_ARQUIVADO/<EQ>/<ID>/<REV>/`) serve de fonte. Compare `sha256sum` com o SHA registrado (aba de histórico do contêiner) antes de copiar de volta;
   3. **backup** do armazenamento (restaure sempre banco e arquivos juntos), copiando só os arquivos afetados.
4. Depois de restaurar, rode `occ files:scan --path=<conta de serviço>/files/CDE/<OBRA>` e `occ bimcde:integrity:verify <OBRA> --full`. A volta ao normal gera `integrity.recovered`.
5. `orphan`: confirme de onde veio. Se for legítimo e quiser registrar, envie-o pelo fluxo (WIP → revisão); se não for, mova para fora da área (não há remoção automática).
6. `occ bimcde:consistency:check <OBRA>` mostra, de uma vez, divergências de pastas, grupos, shares, membros e arquivos (só leitura); `occ bimcde:repair <OBRA>` reconcilia o que for reparável.

## Obra sensível

- Ver se a obra está marcada: `occ bimcde:project:sensitive <CÓDIGO>`.
- Ligar o modo: `occ bimcde:project:sensitive <CÓDIGO> --enable`. O comando lista os compartilhamentos externos que já existem. Eles **não** são removidos: revise a lista e exclua os que não devem continuar (eles não podem mais ser editados).
- Uma pessoa que tenta criar link público, compartilhar por e-mail ou federado recebe a mensagem de recusa. A tentativa fica na auditoria da obra (`share.blocked_sensitive`).
- O link de download direto (`remote.php/direct/…`) também é recusado nos arquivos da obra. Se o setup check avisar que a pasta de uma obra sensível não foi encontrada, rode `occ bimcde:repair <CÓDIGO>`.
- Depois de atualizar o app (a versão muda), rode `occ upgrade`: sem isso o Nextcloud fica em modo de manutenção e o job de revogação de tokens não é agendado.
- Ordem em ambiente de desenvolvimento: `dev/seed.sh` usa a conta `cde` por WebDAV; rode-o **antes** de `occ bimcde:service-account:harden`.
- Desligar o modo: `occ bimcde:project:sensitive <CÓDIGO> --disable`. Fica na auditoria (`project.sensitive_disabled`).
