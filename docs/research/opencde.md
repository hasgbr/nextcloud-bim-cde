# OpenCDE (buildingSMART): estudo de fluxos, sem implementar API externa

- **Etapa:** 0.4 · **Usado em:** 3.x (modelo e conversores BCF) e 5.x (contêineres e versões)
- **Decisão do usuário (D5):** a v1 **não** expõe API externa. As specs servem só para desenhar os fluxos e o modelo interno, e para manter aberta uma v2.

## Fontes lidas (commits fixados)

| Spec | Repositório / branch | Commit | Licença |
|---|---|---|---|
| BCF-API 3.0 | `github.com/buildingSMART/BCF-API` `release_3_0` | `701e5ceb3548` | CC BY-ND 4.0 (arquivo `LICENSE`) |
| Foundation API 1.1 | `github.com/buildingSMART/foundation-API` `release_1_1` | `2c552eae435d` | verificar antes de qualquer cópia |
| Documents API 1.0 | `github.com/buildingSMART/documents-API` `release_1_0` (`swagger.yaml`) | `938bd7636e09` | verificar antes de qualquer cópia |
| BCF-XML 3.0 (XSD, para a 3.6) | `github.com/buildingSMART/BCF-XML` `release_3_0` | `bc48611d0d7a` | sem `LICENSE` na raiz; verificar na 3.6 |

Este documento **parafraseia** as specs. Não copiar trechos para o repositório: a CC BY-ND permite redistribuir **sem alteração** e com atribuição, mas não permite derivados.

## 1. Foundation API 1.1: o que se aproveita

- Serviços: `versions` (descoberta de APIs), `auth` (OAuth2 authorization code, com registro dinâmico opcional) e `current-user`.
- Convenções úteis **também para as rotas internas**:
  - datas ISO 8601/RFC 3339 com fuso;
  - `null` ≠ lista vazia;
  - campos desconhecidos ignorados;
  - corpo de erro padronizado `{message}`;
  - ETag/If-None-Match para cache;
  - PUT substitui o recurso inteiro.
- **v1:** nada disso é exposto. As rotas internas adotam as convenções de data, erro e null.

## 2. BCF-API 3.0: fluxos e mapeamento para o modelo interno (fase 3)

### 2.1 Entidades
| Spec | Conceito | Tabela interna (plano 3.1) | Observação |
|---|---|---|---|
| Project | obra; `project_id` | `projects` (`code` como `project_id`) | |
| Project extensions | listas permitidas: `topic_type`, `topic_status`, `topic_label`, `priority`, `users`, `stage`, mais `project_actions`/`topic_actions`/`comment_actions` padrão | `project_extensions` | os valores são **códigos** e o rótulo é traduzido na UI |
| Topic | `guid` (UUID gerado por cliente **ou** servidor) + `server_assigned_id` (legível, único por projeto, imutável) | `topics` (`guid`, `server_assigned_id` = `OBR1-0042`) | §3.2.9 da spec |
| Comment | `guid`, `comment`, `viewpoint_guid` opcional | `comments` | |
| Viewpoint | câmera (perspectiva/ortográfica), `lines`, `clipping_planes`, `bitmaps`, `snapshot`, `components` (`selection`, `coloring`, `visibility` com `default_visibility` + `exceptions` + `view_setup_hints`) | `viewpoints` (JSON por bloco) | `pdf_markup` é extensão **nossa** (BCF não tem viewpoint 2D) |
| Files (header) | modelos ligados ao tópico (`ifc_project`, `filename`, `reference`) | `topic_files` | |
| Document reference / Documents | documento interno ou URL externa | `doc_refs` | na v1, o documento é sempre um arquivo do NC (fileId) |
| Related topics | lista de guids | `related_topics` | |
| Topic/Comment **events** | histórico por campo (`status_updated`, `title_updated`, `label_added`…, com data e autor). A criação gera eventos para todos os campos iniciais (§3.9). | **não previsto no plano** | **Recomendação:** acrescentar `bimcde_topic_events` (somente inserção) na 3.1, alimentado pelo serviço de apontamentos. Serve ao "histórico" da UI (3.3) e ao Activity (4.3). |

### 2.2 Autorização por entidade (§1.2 e §3.1.5)
- Padrões do projeto nas extensions (`topic_actions`, `comment_actions`, listas de status permitidas).
- Cada entidade pode trazer `authorization` com variações locais quando `includeAuthorization=true`. O cliente **substitui** as chaves padrão pelas locais.
- Ações típicas: `update`, `updateRelatedTopics`, `updateDocumentReferences`, `updateFiles`, `createComment`, `createViewpoint`, `delete`. As listas `topic_status` etc. limitam as transições oferecidas.
- **Uso interno:** a UI (3.3) esconde botões com base nesse bloco. O servidor **revalida tudo**; o bloco é só uma dica para a UI.

### 2.3 Ciclo de vida típico
1. O cliente lê as extensions → mostra tipos, status e usuários permitidos.
2. Cria o tópico → o servidor atribui `server_assigned_id` e eventos de criação.
3. Adiciona viewpoints (com snapshot) e comentários (que podem apontar para um viewpoint).
4. Atualiza status e responsável → eventos `status_updated`/`assigned_to_updated`.
5. Liga documentos e arquivos.
6. Fecha.

Consultas usam OData (`$filter`, `$orderby`, `$top`, `$skip`). O subset previsto na 3.2 é suficiente.

### 2.4 JSON Schemas (testes de contrato da 3.2)
- `Schemas/` na branch `release_3_0` tem 52 arquivos `.json`, agrupados em `Collaboration/{Action,Comment,Document,DocumentReference,Events,File,RelatedTopic,Topic,Viewpoint}`, `Project/`, `User/` e `error.json`. Os que declaram `$schema` usam **draft-03**.
- Licença CC BY-ND 4.0: redistribuição **inalterada** com atribuição é permitida.
- **Decisão:** não versionar os schemas agora. Na 3.2, um script `dev/tools/fetch-bcf-schemas.sh` baixa a pasta `Schemas/` no commit fixado acima para `tests/contract/schemas/` (no `.gitignore`), confere o sha256 e o CI executa o mesmo script. Evita misturar licenças no repositório AGPL e no tarball da loja.

## 3. Documents API 1.0: conceitos para a fase 5

Paths do `swagger.yaml`:
- seleção: `POST /select-documents` → URL de UI do servidor → callback com `selected_documents_url` → `GET` → lista de `DocumentVersion`;
- download, metadados e versões: links `document_version`, `document_version_metadata`, `document_version_download`, `document_versions`, `document_details` (schema `DocumentVersionLinks`);
- upload em etapas: `POST /upload-documents` → `upload_ui_url` → callback → `POST upload_documents_url` com `files[]` (`size_in_bytes`, `session_file_id`) → `documents_to_upload[]` com `upload_file_parts` (`MultipartFormData` com `prefix`/`suffix`), `upload_completion` e `upload_cancellation`;
- `POST /document-versions` com `document_ids` → a versão mais recente de cada.

Schemas relevantes:
- `DocumentVersion`: `links`, `version_number` (texto livre), `version_index` (inteiro sequencial), `creation_date`, `title`, `file_description` (`name`, `size_in_bytes`), `document_id`;
- `DocumentMetadataEntry`: `name`, `value[]`, `data_type`.

### Mapeamento para o modelo interno (5.1)
| Documents API | Interno |
|---|---|
| `document_id` (estável entre versões) | `containers.id` (e o ID padronizado em `container_id`) |
| `version_number` (texto para humanos) | código formatado da revisão (`C02`/`S02`, ou `C02.04` para WIP), gerado pelo `StateFormatter` no idioma da obra |
| `version_index` (sequencial) | ordem em `container_revisions` |
| `file_description.size_in_bytes` | `container_revisions.size` |
| metadados (`name`/`value[]`/`data_type`) | estado, adequação, classificação, título e campos da nomenclatura (5.2). A exportação CSV da 5.9 usa essas mesmas chaves, para uma v2 com API não precisar de remapeamento. |
| seleção pela UI do servidor | o seletor de contêineres do app (pacotes 5.5, vinculação de documentos em apontamentos 3.5) segue o mesmo padrão: escolhe contêiner **e versão**, nunca o caminho de arquivo |
| upload em partes + conclusão | **não aplicável na v1:** o upload é nativo do NC (WebDAV/chunking) no WIP |

## 4. O que fica explicitamente fora da v1
OAuth2, CORS, tokens Bearer, rotas `/foundation`, `/bcf/{v}` e `/documents/{v}` acessíveis de fora, registro dinâmico de clientes e eventos via API. Ver a fase 6 do plano (registro para uma v2).
