# Verificação de integridade e consistência (etapa 5.11)

Atende os riscos R-02 (alteração fora do fluxo) e R-09 (deriva entre banco, arquivos, shares e grupos) e o ISO-16. A verificação **detecta**; não conserta nada. Restaurar é decisão de quem opera (ver o [runbook](runbook.md), "A verificação de integridade dos arquivos falha").

## O que é conferido
Para cada contêiner da obra, as cópias **vigentes** das áreas controladas:

| Cópia | Registro de referência |
|---|---|
| Compartilhada (`01_COMPARTILHADO/<EQ>`) | a decisão `approved` da revisão vigente (`shared_rev`) |
| Publicada (`02_PUBLICADO/<EQ>`) | a decisão `accepted` da revisão vigente (`published_rev`) |

O registro (`bimcde_container_revisions`, só inserção) guarda o `sha256` e o `size` da decisão. A verificação lê o arquivo **do armazenamento** e confere:

| Código | Significado |
|---|---|
| `missing` | o arquivo não existe (ou não pôde ser lido) |
| `size_mismatch` | o tamanho difere do registrado |
| `hash_mismatch` | o conteúdo difere do SHA-256 registrado |
| `no_record` | a cópia vigente não tem SHA-256 registrado para comparar |
| `misplaced` | a cópia vigente existe, mas foi movida para fora da sua pasta (`<área>/<EQ>`, ou `03_ARQUIVADO/<EQ>/<ID>` se arquivada), por exemplo para o WIP ou para a área de outra equipe |
| `orphan` | arquivo (inclusive oculto) em `01_COMPARTILHADO/<EQ>` ou `02_PUBLICADO/<EQ>` que nenhum contêiner referencia, pasta de ID em `03_ARQUIVADO/<EQ>` sem contêiner, ou arquivo solto direto em `03_ARQUIVADO/<EQ>`; só os temporários da aprovação (`.<ID>.review<n>`) são ignorados |
| `folder_missing` | a pasta da obra não foi encontrada |

Como o arquivamento é por **renomeação** (o mesmo arquivo muda de pasta), a cópia vigente continua sendo conferida depois de arquivada.

## Quanto custo: amostra diária
Ler o SHA-256 de tudo todo dia é caro. O job diário lê o conteúdo de:

- **tudo o que mudou** desde a última execução (`mtime` do armazenamento maior que o instante da execução anterior);
- **tudo o que a execução anterior adiou ou achou com problema**: um problema não some no dia seguinte só por o arquivo não cair na amostra;
- **uma amostra de 10%**, determinística por arquivo e dia (a mesma execução repetida no dia lê os mesmos; amanhã, outros). Em média todo arquivo é relido a cada ~10 dias.

A **primeira execução** de uma obra (sem resultado anterior) lê tudo, como um `--full`; o job lê as obras da verificação mais antiga primeiro e para depois de 30 minutos, deixando o resto para a próxima execução.

Existência e tamanho são conferidos em **todos**. `occ bimcde:integrity:verify --full` lê tudo.

### Janela de graça
Uma aprovação troca arquivos e registros em passos. Arquivos alterados há **menos de 30 minutos** (`--grace=<segundos>`) ficam para a próxima execução e aparecem como `deferred`; os contêineres cuja aprovação (`approving`) ou publicação (`accepting`) está em andamento, ou que mudaram há menos que a graça, também ficam para depois (esse adiamento por contêiner ainda não tem limite de execuções seguidas, ao contrário do adiamento por arquivo; um pedido preso em `approving` impede a conferência daquele contêiner até ser resolvido — revisão N3, F15, previsto para a 0.5.1). Assim a verificação não acusa uma aprovação em andamento como adulteração. O adiamento vale por no máximo **duas execuções seguidas** por arquivo: quem mexe no arquivo todo dia não escapa para sempre (na terceira ele é lido mesmo assim).

## Quando divergir
Na primeira execução que acha problema (ou quando o conjunto de problemas muda):

1. auditoria `integrity.failed` (contagem por código), na trilha encadeada da obra;
2. notificação `integrity_warning` aos **administradores** da obra;
3. aviso na barra lateral do arquivo afetado (só para administradores) e cartão **Integridade dos arquivos** na aba Auditoria.

Quando tudo volta ao normal: auditoria `integrity.recovered`. Repetir a verificação sem mudança não repete aviso nem auditoria.

## Limites conhecidos
- A data de modificação (`mtime`) vem do armazenamento, mas quem tem acesso ao disco ou envia com `X-OC-MTime` pode ajustá-la: uma alteração com `mtime` antigo só é pega pela amostra (~10 dias em média) ou por `--full`. Rode `--full` periodicamente (por exemplo, semanalmente) em obras sensíveis.
- Se o limite de nós da procura de órfãos for atingido, o resultado marca `incomplete` (a interface avisa) e a ordem das equipes gira a cada dia. O resultado guarda no máximo 100 problemas (a contagem é exata).
- Não há trava entre o job e `occ bimcde:integrity:verify` rodando ao mesmo tempo: a auditoria e o aviso podem sair em dobro.
- Depois de uma falha no meio de uma retentativa de **arquivamento** (`archive`), o id da cópia vigente pode apontar para um arquivo já removido e aparecer como `missing`; `occ bimcde:repair` e a conferência do histórico do contêiner ajudam a diagnosticar.
- As cópias **arquivadas de revisões antigas** (feitas na aprovação seguinte) não têm SHA-256 no registro de decisões, só na auditoria (`review.revision_archived`); a verificação só confere que o contêiner delas existe.
- Quem altera arquivo **e** banco (registro de revisão) consegue esconder a adulteração: use a [trilha de auditoria assinada](audit-chain.md) e backups.
- Arquivos do WIP não são conferidos: são de trabalho e mudam o tempo todo.
- A procura de órfãos visita no máximo 20 000 nós por obra por execução.

## Comandos
- `occ bimcde:integrity:verify [<OBRA>] [--full] [--grace=<s>] [--json]`: roda a verificação como o job (grava o resultado, audita e avisa). Sai com `1` se houver divergência.
- `occ bimcde:consistency:check [<OBRA>] [--json]`: **só leitura**. Junta o `bimcde:repair --dry-run` (pastas, grupos, shares, membros) com existência, tamanho e órfãos, sem ler conteúdo e sem gravar resultado, auditoria ou notificação. Sai com `1` se houver qualquer divergência.

O resultado da última verificação fica em `GET /api/v1/projects/{id}/integrity` (só administrador da obra).
