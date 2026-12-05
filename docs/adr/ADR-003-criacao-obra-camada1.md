# ADR-003 — Criação de obra na camada 1: compensação, conta de serviço nos grupos e montagens

- **Status:** aceito (etapa 1.3, 2026-12-05). Decisão técnica dentro do escopo do plano aprovado; não muda o modelo de permissões nem toca dados existentes.
- **Nível:** N3
- **Evidências:** `tests/Server/Service/ProjectCreationTest.php`, relatório [`docs/test-reports/1.3.md`](../test-reports/1.3.md), pesquisa [`nc35-sharing.md`](../research/nc35-sharing.md) §1 e §3

## Contexto
A etapa 1.3 cria a obra: pastas na conta de serviço, grupos `bimcde-<id>-*` e shares nativos de grupo. Ao implementar no NC 35.0.3, apareceram três pontos que o plano não previa.

1. **Transação.** O plano pedia "tudo dentro de `beginTransaction()`". Mas pastas são criadas no disco: um *rollback* do banco desfaria as linhas do `filecache` e deixaria as pastas no disco sem registro. Grupos e shares também passam por caches e eventos (montagens dos destinatários) que o *rollback* não desfaz.
2. **"Compartilhar só com membros do grupo".** Com `shareapi_only_share_with_group_members=yes` (recomendado pelo próprio plano, R-10), o NC 35 só deixa criar um share para um grupo do qual o *sharer* participa. A regra está no `core/Listener/RestrictInteractionListener.php`, via `RestrictInteractionEvent`, chamado por `Share20\Manager::generalChecks`. A pesquisa 0.4 não tinha achado esse caminho.
3. **Alvo da montagem.** Quando alguém entra num grupo **depois** de o share existir, o aceite automático (`UserAddedToGroupListener` → `DefaultShareProvider::createUserSpecificGroupShare`) cria o sub-share com o alvo `<share_folder>/<nome da pasta>` e ignora o alvo do share de grupo (`/CDE/<CÓDIGO> – <área>`). O resultado era `ele1` com montagens `/ELE` e `/Obra (2)`.

## Opções consideradas
1. Transação de banco englobando tudo (plano original): incoerente pelo motivo 1.
2. **Compensação explícita (saga):** cada efeito registra como desfazê-lo; em qualquer falha, tudo é desfeito em ordem inversa. Pastas só são apagadas se continuarem vazias.
3. Para o ponto 2, desligar a verificação: não há API pública para isso, e seria contornar uma política do administrador.
4. **Conta de serviço como membro de todos os grupos gerenciados.** O `files_sharing` ignora os shares de que o usuário é dono (`MountProvider::filterShares`), então a conta não recebe montagem nenhuma.
5. Para o ponto 3, só o listener de `VerifyMountPointEvent`: não basta, porque o alvo errado já vem gravado no sub-share.
6. **`IShareManager::moveShare($share, $uid)`** (API pública) logo depois de incluir o usuário no grupo, depois de criar `/CDE` na home dele se faltar.

## Decisão
- Opções **2, 4 e 6**.
- O listener de `VerifyMountPointEvent` continua registrado, para quando o NC revalida a montagem (`setCreateParent(true)` só para shares da conta de serviço com alvo em `/CDE`). Uma montagem movida pelo membro é respeitada.
- Conflitos (código, pasta ou grupo já existentes) são detectados **antes** de qualquer efeito: nada que já existia é adotado ou alterado.

## Consequências
- Uma falha no meio da criação deixa o servidor como estava: verificado com falha injetada no 6º share. As pastas vazias desfeitas vão para a lixeira da conta de serviço (efeito inofensivo). Se um passo não puder ser desfeito, a mensagem manda rodar o repair (1.4) e a auditoria registra o que ficou (`not_undone`).
- A conta de serviço aparece na lista de membros dos grupos `bimcde-*`. O `GroupSyncService` a mantém lá; o `MemberService` não a aceita como participante.
- Reavaliar a cada major do NC (R-23): a regra de restrição e o aceite automático são internos (`OC\…`) e podem mudar. A suíte server cobre os dois casos (`testWorksWithShareOnlyWithGroupMembers` e a matriz que confere `/CDE/…`).
