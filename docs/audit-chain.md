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
| `head_mismatch` | o fim da cadeia não confere com a ponta guardada (registros apagados do fim, ou a ponta foi mexida) |
| registros sem selo | inseridos por fora do app (a contagem aparece à parte) |

## O que a conferência **não** prova
- Quem tem acesso ao banco **e** ao `config.php` consegue recalcular todos os selos. A cadeia detecta quem só altera o banco (o caso comum) e quem não conhece o segredo; não impede um administrador do servidor com os dois acessos.
- **Apagar o fim da trilha** e acertar a ponta só é provado por uma **cópia guardada fora do servidor**: a exportação assinada. Conferir a exportação contra o banco (`occ bimcde:audit:verify <OBRA> --file=…`) acusa `database_shorter`/`database_differs`. Guarde uma exportação periodicamente (por exemplo, a cada encerramento de fase).
- Registros anteriores à atualização para esta versão foram selados **no momento da atualização**: a cadeia garante que não mudam dali em diante, não que estavam corretos antes.

## Exportação assinada
`occ bimcde:audit:export <OBRA> --output=<arquivo>` (ou o botão **Exportar trilha assinada**, para o administrador) gera um JSON `bimcde-audit-trail` (versão 1) com a obra, a ponta (`seq` + selo), o ator e a data da exportação, os registros com `seq`/`prev_hash`/`entry_hash` e um selo do documento inteiro. A exportação **recusa** uma trilha que já falha na conferência (409) e uma trilha com mais de 50 000 registros pela interface (use o `occ`, sem limite). A exportação fica registrada (`audit.exported`). O arquivo é gravado com permissão 0600 e nunca sobrescreve outro. O selo do documento só confere na mesma instância (mesmo `secret`).

`occ bimcde:audit:verify --file=<arquivo>` confere selo, sequência e ponta do arquivo e, por padrão, o compara com o banco.

## Relatório de participação
Aba "Membros" → **Relatório de participação** (só o administrador; participações de usuário). Mostra, a partir da trilha, o que a pessoa **fez** (total, por ação, primeira e última atividade, até 5 000 registros), o que **leu** (quando a auditoria de leituras estava ligada), o que **recebeu** (registros sobre a participação: entrada, mudanças, encerramento) e os últimos 500 registros com `seq` e selo. Formatos JSON e CSV; cada geração fica na trilha (`member.report_exported`). Para grupos não há atividade individual (`activityAvailable = false`). O relatório vale também depois de encerrada a participação, que é o uso previsto no ISO-16.

## Auditoria de leituras (obras sensíveis)
Só para obras com o modo sensível. Ligar: `occ bimcde:project:sensitive <OBRA> --audit-reads` (desligar: `--no-audit-reads`; desligar o modo sensível desliga a auditoria). Cada leitura de arquivo da obra (download, WebDAV, visualizador) grava `file.read` com o nome do arquivo; leituras do mesmo usuário e arquivo dentro de 10 minutos são uma só. **Custo:** com ao menos uma obra auditada, cada leitura de arquivo no servidor busca o arquivo na pasta de cada obra auditada (o resultado é guardado por 10 minutos; 60 s quando o arquivo não pertence a obra auditada). A lista de obras auditadas fica em `audit_reads_projects` (configuração do app), mantida ao ligar e desligar a auditoria. Sem obra auditada, o custo é uma leitura de configuração.

## Rotas internas
Ver `docs/api.md`, seção "Auditoria encadeada (etapa 5.10)".

## Limites conhecidos
- A auditoria de leituras não cobre acesso direto a disco nem leituras feitas por miniaturas e antivírus que não passem pelo sistema de arquivos do Nextcloud.
- A exportação pela interface é limitada (50 000 registros); a conferência percorre em lotes de 1 000.
- Registros de obras excluídas ficam na trilha (cadeia própria) e continuam conferíveis.
