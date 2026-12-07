# Revisão N3 — etapa 5.3 (decisão A)

Revisão independente (modelo Opus, somente leitura) do fluxo de revisão. Foco: autorização, injeção de caminho, janelas de perda de dados, integridade, negação de serviço, contexto do job. Os achados estão ordenados por gravidade com o que foi feito.

## O que estava correto
IDs de pedido, contêiner e arquivo são sempre limitados à obra; membro/líder da equipe dona exigidos em enviar, aprovar, rejeitar e retirar; autoaprovação bloqueada no servidor e auditada; o conteúdo em revisão só sai para a equipe dona (administrador de fora da equipe recebe 404), como anexo com `nosniff`; sem injeção de caminho (extensão `[A-Za-z0-9]{1,8}`, campos do nome alfanuméricos, códigos de equipe validados); `claim` é uma troca condicional correta e o índice único dá no máximo um pedido aberto por contêiner; hashes conferidos na origem, no destino, na revisão anterior e no arquivo; eventos com argumentos na ordem certa.

## Achados e resolução
| # | Gravidade | Achado | Resolução |
|---|---|---|---|
| 1 | Alta | Pedido preso em `freezing`/`approving` para sempre: o QueuedJob sai da fila antes de rodar, então uma queda no meio da cópia não é retomada e o contêiner fica bloqueado | `ReviewRecoveryJob` + `recoverStuck()` sobre `touched_at` (migration `Version000503`); teste `testAStuckRequestIsRetakenByTheRecoveryJob` |
| 2 | Alta | A pasta compartilhada podia ficar sem a revisão vigente, ou com conteúdo não aprovado, com o banco dizendo `pending`; o líder ainda podia rejeitar | cópia conferida sob nome provisório antes de qualquer mudança; só depois apagar o antigo e renomear; falha depois disso mantém `approving` (não rejeitável) e é retomada; testes `testAnInterruptedSwapIsFinishedWithoutLosingTheArchive`, `testAFailedCopy…` |
| 3 | Média | A aprovação podia apagar um arquivo não arquivado (um arquivo qualquer com o mesmo nome) | só apaga o arquivo cujo id é o da revisão registrada e já arquivada; senão aborta; teste `testAFileThatIsNotTheRegisteredRevisionIsNeverDeleted` |
| 4 | Média | `fail()` sobrescrevia o estado sem condição; duas execuções simultâneas podiam reabrir um pedido aprovado | `markFailed` condicional e gravação da decisão por `claim` dentro da transação; reserva da execução por `lease`; teste `testTwoRunnersCannotTakeTheSameRequest` |
| 5 | Média | Adequação, título, etc. eram gravados no contêiner já no envio e não voltavam em rejeição/cancelamento | guardados em `proposed` e aplicados só em `commitApproval`; teste `testTheProposedMetadataOnlyReachesTheContainerWhenApproved` |
| 6 | Média | A trava de arquivo (`ILockingProvider`) prevista no plano não foi implementada | a conferência passou a incluir o etag (mtime + tamanho + etag antes e depois); a API de lock do arquivo não é pública. Aceito e documentado em `docs/workflow.md` |
| 7 | Baixa | Rejeitar e cancelar não eram transacionais | numa transação (troca de estado + histórico + auditoria) |
| 8 | Baixa | Duas retiradas simultâneas somavam duas versões | `ContainerMapper::claimState`; teste `testTwoWithdrawalsAtOnceOnlyOneChangesTheState` |
| 9 | Baixa | O job não reconferia o papel do aprovador nem se a obra seguia ativa | reconferência no início de `performApprove` |
| 10 | Baixa | Pasta de WIP que não é equipe causava 500 | mapeado para erro de validação |
| 11 | Baixa | Um contêiner podia trocar de formato entre revisões (`X.ifc` → `X.rvt`) | recusado (`assertSameFileType`); teste `testAContainerKeepsItsFileType…` |
| 12 | Nit | `setSelfApproval` substituía o bloco `workflow`; `error` mostrava texto bruto de exceção; listas sem paginação; pasta de arquivo dependente do `document_language` atual; cancelar não publica evento | bloco mesclado; só mensagens do próprio fluxo vão para o pedido; os demais ficam documentados em "Limitações conhecidas" |
