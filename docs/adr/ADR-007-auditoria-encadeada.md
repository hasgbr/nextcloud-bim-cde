# ADR-007 — Trilha de auditoria com selos HMAC encadeados por obra

- **Status:** aceito (2026-12-07)
- **Etapa:** 5.10 · **Nível:** N3

## Contexto
O plano (5.10, R-02) pede uma trilha de auditoria na qual cada registro contém o hash do anterior, para que adulterações sejam detectáveis, mais `occ bimcde:audit:verify` e uma exportação assinada. A tabela `bimcde_audit` já existe, é só de inserção e recebe gravações de vários processos (web, jobs, occ) ao mesmo tempo.

## Opções consideradas
1. **SHA-256 simples encadeado** (sem chave): quem altera o banco recalcula a cadeia inteira a partir do ponto alterado e ninguém percebe.
2. **HMAC-SHA256 com chave derivada do `secret` do `config.php`**, encadeado por obra, com linha de ponta travada por `SELECT … FOR UPDATE`.
3. **Cadeia global única**: simples, mas todas as obras disputam a mesma linha de ponta e a trilha de uma obra só se confere junto com as outras.
4. **Âncora externa** (carimbo de tempo, blockchain, syslog remoto): resolve o truncamento, mas depende de infraestrutura que o app não controla.

## Decisão
Opção 2, mais a exportação como âncora manual (opção 4 simplificada: o arquivo guardado fora do servidor).

- Um selo por registro: `HMAC(chave, canônico(prev_hash, chain_id, seq, project_id, actor, action, object_type, object_id, data, created_at))`; JSON canônico com chaves ordenadas e sem escape de Unicode/barras; chave = `HMAC(secret, "bimcde:audit-chain:v1")`. `AuditHasher::VERSION = 1` permite trocar o formato no futuro.
- Uma cadeia por obra (`chain_id` = id da obra; 0 para registros sem obra); índice único `(chain_id, seq)` impede dois registros com o mesmo número mesmo se a trava falhar.
- Gravação serializada por `bimcde_audit_head` (uma linha por cadeia): `insertIgnoreConflict` + `SELECT … FOR UPDATE`; transação própria só quando o chamador não tem uma (as gravações de auditoria feitas dentro de transações de domínio entram nelas).
- A migration sela os registros existentes (por obra, em ordem de `id`) em `postSchemaChange`, em lotes de 500; cada lote é uma transação que trava a ponta da cadeia, sela e move a ponta, então uma queda no meio deixa a cadeia consistente (a nova execução recomeça da ponta) e gravações novas durante a atualização entram na fila da trava em vez de repetir números de ordem. Isso é dito na documentação: o histórico anterior só é garantido dali em diante.
- A conferência percorre em lotes de 1 000 e devolve no máximo 20 problemas por cadeia, com o número de ordem e um código estável.

## Consequências
- **Detecta:** alteração, inserção por fora (inclusive linhas fora da cadeia, com `seq` inválido ou cadeia errada), exclusão no meio, cadeia e ponta apagadas (obra sem registros) e exclusão **descuidada** do fim (ponta não acertada), para quem altera só o banco; falsificação sem conhecer o `secret`.
- **Não detecta:** um atacante com banco **e** `config.php` (recalcula tudo); exclusão do fim **com a ponta ajustada** (a linha `bimcde_audit_head` não é autenticada), **sem uma exportação guardada fora**. Uma alternativa avaliada e adiada foi um MAC sobre a ponta: ainda deixaria passar o retrocesso a uma ponta antiga restaurada de backup, e só a exportação fora do servidor resolve de fato. Registrado no guia como limitação, junto da recomendação de exportar periodicamente. Rotacionar o `secret` do Nextcloud invalida todos os selos: é preciso reselar (não há comando; é uma operação deliberada de administração, a registrar em ADR própria se necessária).
- A gravação de auditoria passa a custar uma transação curta e a trava da ponta da obra; obras com muita escrita simultânea veem os registros se enfileirarem.
- A tabela continua só de inserção pelo app; o `occ`/SQL manual por fora é justamente o que a cadeia acusa.
- Mudança de schema (4 colunas + 1 tabela + 2 índices): migrations `Version000510Date20261220000000` e `…000100`.
