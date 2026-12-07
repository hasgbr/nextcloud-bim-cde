# Trilha de auditoria encadeada, relatório de participação e auditoria de leituras (etapa 5.10)

Atende o ISO-16 (ABNT NBR ISO 19650-5: trilha de auditoria, revogação de acessos ao fim da participação, projeto sensível) e o risco R-02 (alteração fora do fluxo). Decisão de projeto em [ADR-007](adr/ADR-007-auditoria-encadeada.md).

## O que é a cadeia
Cada registro de `bimcde_audit` recebe, ao ser gravado, um **selo** (`entry_hash`): HMAC-SHA256 de uma forma canônica do registro (obra, ator, ação, objeto, dados, data), do número de ordem (`seq`) e do selo do registro anterior (`prev_hash`). Cada obra tem a sua cadeia (`chain_id` = id da obra; registros sem obra ficam na cadeia 0). A chave do HMAC é derivada do `secret` do `config.php` com um rótulo fixo (`bimcde:audit-chain:v1`); sem ela, não se forja um selo válido.

A gravação é uma transação: trava a linha da ponta da cadeia (`bimcde_audit_head`, `SELECT … FOR UPDATE`), lê `seq`/selo, grava o registro e move a ponta. Duas gravações simultâneas na mesma obra se enfileiram; obras diferentes não se bloqueiam. Se o código que audita já está numa transação, o registro entra nela (e some junto se ela for desfeita).

## O que a conferência detecta
`occ bimcde:audit:verify` e o botão **Verificar integridade** da aba "Auditoria" percorrem a cadeia e acusam, por registro:

| Código | Significado |
|---|---|
| `hash_mismatch` | o registro foi alterado depois de gravado (ator, ação, objeto, dados ou data) |
| `prev_mismatch` | o registro não continua o anterior (foi movido ou inserido no meio) |
| `gap` | falta um registro antes deste (foi apagado no meio) |
| `wrong_chain` | o registro pertence a outra obra que não a da sua cadeia |
| `head_mismatch` | o fim da cadeia não confere com a ponta guardada: pega apagamento **descuidado** do fim (a ponta não é autenticada; ver abaixo) |
| `empty` | a obra não tem nenhum registro (toda obra tem ao menos a criação): cadeia e ponta foram apagadas |
| registros fora da cadeia | linha com selo mas com `seq` menor que 1 ou cadeia diferente da obra: plantada por fora; é contada à parte e reprova a conferência |
| registros sem selo | inseridos por fora do app (a contagem aparece à parte) |

## O que a conferência **não** prova
- Quem tem acesso ao banco **e** ao `config.php` consegue recalcular todos os selos. A cadeia detecta quem só altera o banco (o caso comum) e quem não conhece o segredo; não impede um administrador do servidor com os dois acessos.
- **Apagar o fim da trilha**: a ponta (`bimcde_audit_head`) **não é autenticada**; quem tem acesso só ao banco pode apagar os últimos registros e acertar a ponta para o novo último, e a conferência passa. Isso só é provado por uma **cópia guardada fora do servidor**: a exportação assinada. `head_mismatch` pega apenas o apagamento descuidado. Conferir a exportação contra o banco (`occ bimcde:audit:verify <OBRA> --file=…`) acusa `database_shorter`/`database_differs`. Guarde uma exportação periodicamente (por exemplo, a cada encerramento de fase).
- Registros anteriores à atualização para esta versão foram selados **no momento da atualização**: a cadeia garante que não mudam dali em diante, não que estavam corretos antes.

## Exportação assinada
`occ bimcde:audit:export <OBRA> --output=<arquivo>` (ou o botão **Exportar trilha assinada**, para o administrador) gera um JSON `bimcde-audit-trail` (versão 1) com a obra, a ponta (`seq` + selo), o ator e a data da exportação, os registros com `seq`/`prev_hash`/`entry_hash` e um selo do documento inteiro. A exportação **recusa** uma trilha que já falha na conferência (409) e uma trilha com mais de 50 000 registros pela interface (use o `occ`, sem limite). A exportação fica registrada (`audit.exported`). O arquivo é gravado com permissão 0600 e nunca sobrescreve outro. O selo do documento só confere na mesma instância (mesmo `secret`).

`occ bimcde:audit:verify --file=<arquivo>` confere selo, sequência, ponta e o campo `time` do arquivo e, por padrão, o compara com o banco (cada selo do arquivo tem de existir igual no banco e a cadeia do banco também tem de passar na conferência). O documento só leva os registros que a conferência acabou de ver; os gravados durante a exportação ficam para a próxima.

## Relatório de participação
Aba "Membros" → **Relatório de participação** (só o administrador; participações de usuário). Mostra, a partir da trilha, o que a pessoa **fez** (total, por ação, primeira e última atividade, até 5 000 registros), o que **leu** (quando a auditoria de leituras estava ligada), o que **recebeu** (registros sobre a participação: entrada, mudanças, encerramento) e os últimos 500 registros com `seq` e selo. Formatos JSON e CSV; cada geração fica na trilha (`member.report_exported`). Para grupos não há atividade individual (`activityAvailable = false`). O relatório vale também depois de encerrada a participação, que é o uso previsto no ISO-16.

## Auditoria de leituras (obras sensíveis)
Só para obras com o modo sensível. Ligar: `occ bimcde:project:sensitive <OBRA> --audit-reads` (desligar: `--no-audit-reads`; desligar o modo sensível desliga a auditoria). Cada leitura de arquivo da obra (download, WebDAV, visualizador) grava `file.read` com o nome do arquivo; leituras do mesmo usuário e arquivo dentro de 10 minutos são uma só. **Custo:** com ao menos uma obra auditada, cada leitura de arquivo no servidor busca o arquivo na pasta de cada obra auditada (o resultado é guardado por 10 minutos; 60 s quando o arquivo não pertence a obra auditada). A lista de obras auditadas fica em `audit_reads_projects` (configuração do app), mantida ao ligar e desligar a auditoria. Sem obra auditada, o custo é uma leitura de configuração.

## Rotas internas
Ver `docs/api.md`, seção "Auditoria encadeada (etapa 5.10)".

## Limites conhecidos
- Registros sem selo (por exemplo, gravados por código antigo ainda em memória durante uma atualização, ou plantados) reprovam a conferência e **impedem a exportação** até serem resolvidos; não há comando para selá-los: trate pelo runbook.
- A trava da ponta de uma obra dura até o fim da transação de quem registra; quando a auditoria é gravada dentro de uma transação longa, outros registros da mesma obra esperam por ela.
- O ID do selo cobre os campos do registro, não o campo legível `time` do arquivo exportado (a conferência do arquivo confere `time` contra `created_at`).
- A exportação pelo `occ` monta a trilha inteira em memória (sem limite de registros): em cadeias muito grandes, use um limite de memória adequado.
- A deduplicação das leituras usa o cache distribuído do Nextcloud (Redis/APCu): sem memcache configurado, cada leitura é registrada e a busca roda em toda leitura.
- A auditoria de leituras não cobre acesso direto a disco nem leituras feitas por miniaturas e antivírus que não passem pelo sistema de arquivos do Nextcloud.
- A exportação pela interface é limitada (50 000 registros); a conferência percorre em lotes de 1 000.
- Registros de obras excluídas ficam na trilha (cadeia própria) e continuam conferíveis.
