# Arquivamento, retenção e encerramento da obra (etapa 5.6)

Atende o ISO-09 (arquivado guarda o histórico completo e é somente leitura). Rotas internas, fora do OCS, com sessão e CSRF
(`/index.php/apps/bimcde/api/v1/projects/{id}/…`); não há API pública (D5).

## Arquivar um contêiner
`ArchiveService::archiveContainer` — **só o administrador da obra**. Recusa (409, nada muda) um contêiner já arquivado, com pedido de revisão
aberto ou como item de um pacote aberto (`draft`/`submitted`/`authorized`/`accepting`).

1. **Plano sem efeito colateral.** Para cada arquivo vigente (compartilhado e publicado) confere o `sha256` com o registrado na última linha
   `approved`/`accepted` do histórico; se não bate, recusa (409) com o nome do contêiner. Um contêiner que só tem WIP guarda uma **cópia** do arquivo
   como revisão `A00` (o WIP é do usuário e nunca é movido nem apagado).
2. **Movimentação por renomeação** dentro do mesmo storage (o `fileid` não muda) para `03_ARQUIVADO/<EQUIPE>/<ID>/<REV>/`, com
   compensação: se algo falha no meio, o que já foi movido volta. A letra da pasta segue o idioma dos documentos da obra (ver `workflow.md`).
3. **Uma transação no banco:** `claimState(estado atual → archived)` condicional, linha imutável em `container_revisions` com decisão
   `archived` (código, `sha256`, tamanho, autor, motivo), `archived_rev`, auditoria `container.archived`; tags de sistema "CDE: Archived".
   Se outro pedido mudou o contêiner no meio, tudo é desfeito (409).

Arquivar **não é reversível pelo app**. O histórico (revisões, decisões, `sha256`) continua legível na aba CDE do Files.

## Retenção
`retention_years` fica nas configurações da obra (`settings.retention_years`, 0–100; 0 = sem prazo). `GET|PUT …/retention` (administrador e
parte líder leem; só o administrador grava). Para cada contêiner arquivado: `archivedAt`, `expiresAt` (= arquivamento + anos) e situação
`ok`, `expiring` (vence em até 90 dias) ou `expired`, com os totais. O prazo é **informativo**: o app alerta na aba **Arquivo** e na API, e
**nunca apaga** nada. (Notificações pelo sino ficam para uma etapa futura.)

## Encerrar a obra
`ProjectClosureService` — **só o administrador**.

- `GET …/closure`: `canClose`, `blockers` (pedidos de revisão congelando, pendentes ou em aprovação; pacotes enviados, autorizados ou em aceitação),
  contagens e, se já encerrada, os dados do encerramento.
- `POST …/close` (`{reason?}`): grava `status = closed` e `settings.closure` (data, quem, motivo) e executa **etapas retomáveis**, cada uma registrada:
  1. `shares` — todo compartilhamento nativo da obra e cada linha de `bimcde_shares` passam a `READ`;
  2. `wip` — copia as árvores de WIP para `03_ARQUIVADO/_WIP/<EQUIPE>/` (limites: 20 000 arquivos, profundidade 30; o WIP original fica);
  3. `report` — `<CÓDIGO>-final-report.pdf` em `00_GESTAO` (quem encerrou, quando e o motivo; resumo por estado; lista de contêineres com equipe e `sha256`; idioma dos documentos da obra).

  Se uma etapa falha, a obra **continua encerrada** (nenhuma escrita nova é aceita), a resposta traz `warnings` e `complete: false`, e repetir
  a ação conclui só o que falta (botão "Concluir o encerramento"). Auditoria: `project.closed`, `project.close_step_failed`, `project.close_completed`.
- Obra encerrada: novo pedido de revisão, pacote, arquivamento etc. respondem 409; o `occ bimcde:repair` mantém os shares em `READ`
  (`RepairService::expectedShares`). **Reabrir** a obra não existe no app (decisão deliberada; ver limitações).
- Obras **legadas** só ganham as etapas aplicáveis (as demais ficam marcadas como feitas).

## Limitações conhecidas
- Sem notificação pelo sino quando uma retenção vence (só alerta na tela e na API).
- Sem reabertura de obra encerrada.
- O WIP é copiado, não movido: o espaço em disco dobra para esses arquivos; árvores acima dos limites geram aviso e exigem arquivamento manual do excedente.
- Um contêiner arquivado não volta ao fluxo; para trabalhar de novo, crie um novo contêiner com o mesmo conteúdo.
