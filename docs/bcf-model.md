# Modelo de dados dos apontamentos (BCF 3.0)

Etapa 3.1. Os apontamentos do app seguem o **modelo da BCF 3.0** (nomes de campos, viewpoints, componentes), para que a exportação e a importação de `.bcfzip` (3.6 e 3.7) e as rotas internas (3.2) sejam um mapeamento direto. Não há API externa (decisão D5). Este texto é uma paráfrase de trabalho; a especificação está em `docs/research/opencde.md`.

## Tabelas (migration `Version000200Date20261211000000`)

| Tabela | Conteúdo | Observações |
|---|---|---|
| `bimcde_topics` | apontamento (`guid`, `project_id`, `seq`, `server_assigned_id`, tipo, status, título, prioridade, rótulos, autor/datas, responsável, etapa, descrição, prazo) | `guid` único; `(project_id, seq)` único. `server_assigned_id` = código da obra + `-` + `seq` com 4 dígitos (ex.: `OBR1-0042`), imutável |
| `bimcde_topic_files` | modelos vinculados (`file_id` do Nextcloud, `ifc_project`, `filename`, `reference`) | filhos apontam pelo GUID do apontamento |
| `bimcde_comments` | comentários (`guid`, texto, autor, `viewpoint_guid` opcional, edição) | |
| `bimcde_viewpoints` | pontos de vista: `kind` = `3d` ou `pdf`; câmera, linhas, planos de corte, componentes (seleção/visibilidade/cores) em JSON; `pdf_markup` (extensão do app); `snapshot_path` no `IAppData` | BCF não tem viewpoint 2D: o `pdf` só existe aqui e no `.bcfzip` como arquivo extra |
| `bimcde_doc_refs` | referência de documento (arquivo do Nextcloud ou URL) | |
| `bimcde_related_topics` | ligação entre dois apontamentos | par único; vale nos dois sentidos |
| `bimcde_proj_extensions` | listas permitidas da obra em JSON (`topic_type`, `topic_status`, `priority`, `topic_label`, `stage`) | uma linha por obra; sem linha valem as listas padrão de `BcfDefaults` |
| `bimcde_topic_events` | histórico por apontamento (criado, status, responsável, comentário, ponto de vista…) | **somente inserção** (o mapper recusa update/delete). Alimenta a linha do tempo (3.3) e o Activity (4.3) |

Convenções: datas em segundos Unix (BIGINT); nomes ≤ 27 caracteres; sem chaves estrangeiras (a integridade fica com o serviço da 3.2, que apaga os filhos junto com o apontamento); colunas JSON como `Types::JSON`.

## Valores padrão (códigos neutros de idioma)

- **Status:** `open`, `in_progress`, `resolved`, `closed` (Aberto, Em andamento, Resolvido, Fechado).
- **Tipos:** `clash`, `question`, `request`, `comment`, `rfi`.
- **Prioridades:** `low`, `normal`, `high`, `critical`.
- O banco guarda só o código; a interface traduz o rótulo (glossário em `docs/glossario.md`).

## Mapeamento para a BCF

| Campo interno | BCF-API 3.0 (JSON) | BCF-XML 3.0 (`markup.bcf`) | BCF-XML 2.1 |
|---|---|---|---|
| `topics.guid` | `guid` | `Topic/@Guid` | `Topic/@Guid` |
| `server_assigned_id` | `server_assigned_id` | — (só no app) | — |
| `topic_type` / `topic_status` | `topic_type` / `topic_status` | `Topic/@TopicType` / `@TopicStatus` | idem |
| `title`, `description`, `priority`, `stage`, `labels` | idem | `Title`, `Description`, `Priority`, `Stage`, `Labels/Label` | idem |
| `creation_date`/`author`, `modified_*` | `creation_date`/`creation_author`, `modified_*` | `CreationDate`/`CreationAuthor`, `ModifiedDate`/`ModifiedAuthor` | idem |
| `assigned_to` | `assigned_to` | `AssignedTo` | idem |
| `due_date` | `due_date` | `DueDate` | idem |
| `topic_files` | `files` | `Header/File` | `Header/File` |
| `doc_refs` | `document_references` | `DocumentReferences` (3.0) | `DocumentReference` |
| `related_topics` | `related_topics` | `RelatedTopics/RelatedTopic` | `RelatedTopic` |
| `comments` | `comments` | `Comments/Comment` | idem |
| `viewpoints` (`3d`) | `viewpoints` (`perspective_camera`, `orthogonal_camera`, `lines`, `clipping_planes`, `components`) | `Viewpoints/ViewPoint` + `.bcfv` | idem |
| `viewpoints` (`pdf`) | extensão do app | arquivo extra `bimcde-pdf-markup.json` + snapshot | idem |

A tabela da BCF-XML é a referência para a 3.6; conferir os nomes exatos contra os XSD na própria etapa.

## Regras de domínio (aplicadas pelo serviço da 3.2)

- Um apontamento pertence a **uma** obra. O GUID é gerado pelo servidor se o cliente não enviar (e rejeitado se não for um UUID).
- `seq` é por obra, crescente, sem reaproveitamento; em corrida, o índice único `(project_id, seq)` força nova tentativa.
- Excluir o apontamento apaga comentários, pontos de vista (e os snapshots), arquivos, referências, ligações e o histórico (`deleteByTopic`). Só o `admin` da obra exclui.
- O histórico de eventos nunca é editado.

## Desvios da BCF-API 3.0 na API interna (etapa 3.2)

A API interna imita o formato, mas **não** é um servidor BCF-API. Diferenças conhecidas:

- Sem as rotas `GET …/files`, `GET …/document_references`, `GET …/related_topics` e `GET …/viewpoints/{guid}/selection|coloring|visibility`: esses dados vêm dentro do `GET` do apontamento e do ponto de vista. Referências de documento, arquivos e ligações são **substituídos em bloco** por `PUT` (a BCF usa `POST`/`PUT` por item).
- `PUT …/topics/{guid}` é **parcial** (campos ausentes não mudam), e a permissão é julgada sobre os campos que mudam de fato.
- Ligações entre apontamentos são simétricas: uma linha por par (menor GUID primeiro); quem edita qualquer dos lados refaz a lista daquele apontamento.
- Extensões: `extension` por obra tem só as listas; tipo, status, prioridade, etapa e rótulos só são validados quando mudam.
- Limites: 30 pontos de vista (512 KB cada) e 500 comentários por apontamento; filtro por rótulo examina até 20 000 apontamentos.
- Campos extras do app: `kind` e `pdf_markup` nos pontos de vista; `type`, `comment_guid` e `value` nos eventos (além de `actions[]`).
