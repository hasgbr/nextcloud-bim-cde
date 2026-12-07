# Modelo de contêineres, estados e revisões

Etapa 5.1. Referências: ISO 19650-2 §5.1.7 (atributos do contêiner), ISO 19650-1 §12 (estados) e ABNT PR 1015 §6.1 e §6.3 (revisão e versão). Paráfrase; o texto das normas não está no repositório.

## Princípio: o banco e a lógica são neutros de idioma
Nenhuma letra ou rótulo de estado é gravado. O banco guarda o **estado** (`wip`, `shared`, `published`, `archived`) e **números**. A exibição (letra, nome, código) é montada a cada leitura, no idioma de quem lê, por `OCA\BimCde\Workflow\StateFormatter` (PHP) e `src/services/stateFormatter.ts` (interface). Os dois produzem o mesmo código; os testes de ciclo são os mesmos nas duas linguagens.

| Estado (banco) | pt_BR | en |
|---|---|---|
| `wip` | Em andamento — **E** | Work in progress — **W** |
| `shared` | Compartilhado — **C** | Shared — **S** |
| `published` | Publicado — **P** | Published — **P** |
| `archived` | Arquivado — **A** | Archived — **A** |

A letra é a string traduzível `state-letter:<estado>` (nos `.po`). **Idioma que não traduz a letra usa a letra em inglês**, então um idioma novo funciona antes de ser traduzido.

## Tabelas (`Version000500`)
- `bimcde_containers`: ID padronizado do contêiner (único por obra), equipe dona, file ids das cópias WIP/compartilhada/publicada, `state`, `shared_rev`, `published_rev`, `wip_version`, `archived_rev`, adequação, classificação, título, descrição, autoria e datas.
- `bimcde_container_revisions`: **somente inserção** (o mapper recusa `update`, `delete` e `insertOrUpdate`). Cada decisão grava estado, `rev_number`, `version_number`, file id, versão nativa do Nextcloud, `sha256`, tamanho, quem, quando, decisão (`approved`/`rejected`/`authorized`/`accepted`/`archived`; `authorized`, `rejected` e `accepted` vêm dos pacotes, ver `packages.md`), comentário e o resultado do checklist.
- `bimcde_suitability_codes`: códigos de adequação **próprios da obra** (código neutro, estado a que se aplica, rótulo em pt_BR e em inglês). Os códigos padrão vivem em `SuitabilityCatalog` e são traduzidos na exibição, sem linhas no banco.

## Como os números andam (`RevisionCalculator`)
Retrato imutável `RevisionState` (estado, revisão compartilhada, revisão publicada, versão de WIP, revisão de arquivamento).

| Operação | Efeito |
|---|---|
| nova versão no WIP | `wip_version + 1`, estado `wip` |
| aprovar para compartilhamento (decisão A) | `shared_rev + 1`, `wip_version = 0`, estado `shared` |
| publicar (decisão B) | só com `shared_rev ≥ 1`: `published_rev + 1`, `wip_version = 0`, estado `published` |
| arquivar | estado `archived`, números mantidos, `archived_rev` = revisão do estado em que estava |

Um contêiner arquivado é somente leitura: qualquer outra operação lança `InvalidArgumentException`.

## Código exibido
Letra + revisão com 2 dígitos [+ `.` + versão com 2 dígitos]:
- `wip` sem versão: só a letra (`E`/`W`);
- `wip` com versão: letra da revisão compartilhada **seguinte** + `.NN` (`C02.01`: primeira versão do trabalho que vai virar a C02);
- `shared`: `C02`; `published`: `P01`; `archived`: `A` + revisão de arquivamento.

Ciclo de exemplo, o mesmo registro nos dois idiomas:

| Passo | pt_BR | en |
|---|---|---|
| contêiner novo | E | W |
| aprovado | C01 | S01 |
| editado no WIP (2 versões) | C02.01, C02.02 | S02.01, S02.02 |
| aprovado de novo | C02 | S02 |
| publicado | P01 | P01 |
| nova revisão compartilhada | C03 | S03 |
| publicado de novo | P02 | P02 |

Revisão e versão **nunca** entram no nome do arquivo.

## Adequação
Padrão em C (compartilhado): para coordenação, para informação, para revisão e comentários. Padrão em P (publicado): para aprovação contratual, para execução, como construído. Texto original do projeto. `SuitabilityService` junta os padrão aos da obra e só aceita um código no estado ao qual ele pertence.

## O que ainda não existe (etapas seguintes)
Convenção de nomenclatura (5.2), a máquina de estados que de fato muda os números (5.3), histórico e interface (5.4). Nesta etapa só há dados, cálculo e formatação, sem rotas.

## Limitação conhecida: equivalência entre idiomas (R-26)
As mitigações previstas para o risco R-26 (tooltip com o código equivalente no outro idioma, por exemplo `C02` = `S02`, e busca que aceita as duas formas) **não foram implementadas** na fase 5; hoje o código vem pronto do servidor no idioma de quem lê, e os documentos oficiais usam o idioma da obra. Fica para a 0.5.1 (revisão N3 da fase 5, F11).
