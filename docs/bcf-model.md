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

## Pontos de vista 3D no visualizador (3.4)

O visualizador converte o estado do That Open (mundo Y para cima) para a BCF (Z para cima) em `src/viewer/viewpoints/bcfSpace.ts`: ponto BCF `(x, y, z)` ↔ mundo `(x, z, -y)`, descontando a matriz de coordenação base dos modelos (pontos usam a matriz inteira, direções só a rotação). Diferenças em relação ao `Viewpoint.toJSON()` da biblioteca (ver `docs/research/thatopen.md` §9): o vetor "para cima" gravado é o real da câmera (a biblioteca grava um valor fixo), a importação ortogonaliza um "para cima" nulo ou paralelo à direção, e a ortográfica guarda a altura da janela em metros. Planos de corte inclinados não têm representação no visualizador (os cortes de lá são alinhados aos eixos): são ignorados ao abrir, com aviso.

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

A tabela foi conferida na 3.6: os `.bcfzip` gerados validam contra os XSD oficiais (`dev/tools/fetch-bcf-xsd.sh`, só no teste).

## Exportação `.bcfzip` (3.6)

`lib/Bcf/Export/BcfXml.php` (texto XML, puro) + `BcfZipWriter.php` (zip) + `lib/Service/Bcf/BcfExportService.php` (carrega os dados com as regras de acesso). Layout: `bcf.version`, `project.bcfp`, `extensions.xml` (só 3.0), e por apontamento `<guid>/markup.bcf`, `<guid>/<vp>.bcfv`, `<guid>/<vp>.png|jpg` e, havendo marcação em PDF, `<guid>/bimcde-pdf-markup.json`.

Decisões onde as duas versões divergem ou o modelo interno não tem o dado:

| Ponto | Tratamento |
|---|---|
| Autor/responsável | e-mail da conta (ou o uid); `extensions.xml` (3.0) lista os usuários citados |
| `TopicType`/`TopicStatus` (obrigatórios na 3.0) | código interno; se vazio, `comment`/`open` |
| `AspectRatio` (obrigatório na 3.0, não guardado) | largura/altura do PNG do ponto de vista; sem imagem, 16:9 |
| `FieldOfView` na 2.1 | limitado a 45–60 (o XSD da 2.1 exige) |
| `Components` na 2.1 | `Visibility` sempre presente; listas vazias (`Selection`, `Exceptions`, `Lines`) omitidas |
| Ponto de vista sem câmera | sai no `markup.bcf` (com imagem, se houver) mas sem `.bcfv` (a 3.0 exige câmera) |
| Ponto de vista `pdf` | só imagem + `ViewPoint` no markup; os dados da marcação em `bimcde-pdf-markup.json` (`{format, version, markups[{viewpoint_guid, document, pdf_markup}]}`) |
| Referência a documento do app | `DocumentReference` com `Description` = nome do arquivo (sem `DocumentGuid`/`Url`: o arquivo não vai no zip) |
| GUIDs | sempre em minúsculas (a 3.0 só aceita assim) |
| Limites da exportação | 5000 apontamentos e 512 MB por arquivo; XML via arquivos temporários e zip em fluxo; título vazio vira `(untitled)`; 2.1 marca `isExternal="true"` em referências por URL |
| Textos vazios | o elemento é omitido (`NonEmptyOrBlankString`); caracteres de controle do XML são removidos |


## Importação `.bcfzip` (3.7)

Camadas: `lib/Bcf/Import/BcfPackage.php` (zip seguro) → `BcfReader.php` (XML → arrays internos, sem tocar o banco) → `lib/Service/Bcf/BcfImportService.php` (valida de novo e grava). O arquivo é **dado hostil**.

**Zip seguro** (`BcfPackage`): recusa nomes com `..`, caminho absoluto, letra de unidade, `\` que escapa e caracteres de controle (zip-slip); no máx. 30 000 entradas, 256 MB de arquivo, 1 GB expandido, razão de compressão acima de 1000:1 em entrada maior que 1 MB (bomba); cada leitura tem teto (XML 20 MB, imagem 4 MB, JSON 5 MB) e é feita com limite **mesmo que o cabeçalho minta** o tamanho; XML com `DOCTYPE`/`ENTITY` é recusado (XXE e bilhão de risadas) e o parser usa `LIBXML_NONET`. Nada é extraído para o disco.

**Leitor tolerante** (`BcfReader`): detecta 2.0, 2.1 e 3.0 (`bcf.version`; ausente = 2.1; outra versão → recusa). Um campo ou ponto de vista malformado vira **aviso** e é descartado, nunca derruba o resto. Diferenças tratadas:

| Ponto | 3.0 | 2.0 / 2.1 |
|---|---|---|
| Comentários | `Topic/Comments/Comment` | `Comment` irmão de `Topic`, com `Viewpoint Guid` |
| Pontos de vista | `Topic/Viewpoints/ViewPoint` | `Viewpoints` irmão de `Topic` |
| Rótulos | `Labels/Label` | um `Labels` por rótulo |
| Documentos | `DocumentReferences/DocumentReference/Url` | `DocumentReference/ReferencedDocument` |
| Componentes | `Selection`, `Visibility`, `Coloring` | 2.1 igual; **2.0**: lista plana de `Component` com `Selected`, `Visible`, `Color` |

Datas `xs:dateTime` sem fuso valem UTC. Os XSD oficiais **não** são validados na importação (não podem ser distribuídos com o app); a checagem estrutural é a do código. Os arquivos de teste oficiais da buildingSMART (CC BY-ND, não versionados; `dev/tools/fetch-bcf-testcases.sh`) formam o corpus de teste: todos importam sem exceção e com as contagens do XML.

**Regras de gravação** (`BcfImportService`):

| Ponto | Tratamento |
|---|---|
| Política por GUID | `skip` / `overwrite` / `duplicate` (ver `api.md`); GUID de outra obra nunca é tocado; GUIDs de comentário e ponto de vista que existem em outro apontamento ganham GUID novo (o nome da imagem vem do GUID) |
| Autor (R-13) | o e-mail só vira usuário se for de participante ativo (não leitor) **e** o importador for `admin`/`lead` ou for o seu próprio e-mail; senão fica `bcf:<texto>` (até 60 caracteres). Sem autor no arquivo vale o importador |
| Responsável | como o autor: e-mail de participante ativo, **só** se o importador gerencia a obra ou é o próprio e-mail; senão fica em branco (aviso no relatório) |
| Tipo / status | igual (sem distinguir caixa, espaço, hífen) a um item da lista da obra; `Active`→`in_progress`, `New`→`open`, `Done`/`Solved`→`resolved`; senão o padrão (`comment` / `open`) com nota. As listas da obra nunca são alteradas |
| Prioridade / etapa / rótulos | fora da lista (se a obra tem lista) → ignorados com nota; lista vazia aceita qualquer texto (prioridade 32 caracteres, etapa 64) |
| Arquivos e documentos | só nome, projeto IFC e referência em texto (o `file_id` de outro servidor não vale); `Url` só `http(s)` |
| Marcação de PDF | o `file_id` do `bimcde-pdf-markup.json` só vale se o importador **enxerga** aquele arquivo e o nome bate com o registrado; senão o ponto de vista entra só com a imagem |
| Limites | 30 pontos de vista e 500 comentários por apontamento; por arquivo 5000 apontamentos, 50 000 comentários, 10 000 pontos de vista e 10 minutos (o resto não é processado; `skip` continua); o excedente é ignorado com aviso |
| `overwrite` | só os campos presentes no arquivo (sem situação/tipo/título o valor atual fica; valor fora da lista também mantém); gera os mesmos eventos de uma edição (`status_updated`, `assigned_to_updated`, `updated`); comentário sem GUID não se repete (mesma data e texto) |
| Imagens | gravadas sob um nome novo (GUID aleatório), nunca por cima de outra: uma requisição que falha só apaga o que criou |
| Partes de um ponto de vista | câmera, linhas, cortes e componentes são validados separadamente; se o conjunto passa do teto de tamanho saem primeiro os componentes e a câmera fica |
| E-mail como identidade | residual: o e-mail do perfil do Nextcloud não é verificado pelo servidor, então um participante poderia cadastrar o e-mail de um consultor externo para receber a autoria quando um gestor importar um arquivo dele. Por isso só o gestor mapeia e o relatório mostra o resultado; recomenda-se, em obras com consultores externos, conferir o relatório da importação |
| Ligações (`RelatedTopic`) | só entre apontamentos desta obra, depois de gravar tudo |
| Ida e volta | exportar → apagar → importar → exportar dá XML canônico igual (ignorando `ModifiedDate`/`ModifiedAuthor`/`ServerAssignedId`) em 3.0 e 2.1 (teste `BcfImportApiTest`) |

## Regras de domínio (aplicadas pelo serviço da 3.2)

- Um apontamento pertence a **uma** obra. O GUID é gerado pelo servidor se o cliente não enviar (e rejeitado se não for um UUID).
- `seq` é por obra, crescente, sem reaproveitamento; em corrida, o índice único `(project_id, seq)` força nova tentativa.
- Excluir o apontamento apaga comentários, pontos de vista (e os snapshots), arquivos, referências, ligações e o histórico (`deleteByTopic`). Só o `admin` da obra exclui.
- O histórico de eventos nunca é editado. Excluir um comentário ou ponto de vista grava `comment_deleted` / `viewpoint_deleted` (autor e texto) e, quando quem exclui não é o autor, a auditoria `bcf.comment_deleted` / `bcf.viewpoint_deleted`; editar um comentário guarda o texto anterior no evento (`previous`, até 2000 caracteres).
- Obra encerrada (`status=closed`) é somente leitura: `BcfPolicy` nega toda escrita e a listas da obra recusam alteração.
- Tamanhos: `topic_type`, `topic_status` e `priority` até 32 caracteres; autores e `stage` até 64; `title` 255. Título, descrição, rótulos e comentários passam por `BcfText::clean` (sem caracteres de controle, sem espaços nas pontas).
- Índice `bimcde_rel_related` em `bimcde_related_topics(related_guid)` (migration `Version000300`) para achar as ligações do outro lado do par.
- Ponto de vista de PDF cujo arquivo o usuário não vê: imagem e marcação não são entregues.

## Desvios da BCF-API 3.0 na API interna (etapa 3.2)

A API interna imita o formato, mas **não** é um servidor BCF-API. Diferenças conhecidas:

- Sem as rotas `GET …/files`, `GET …/document_references`, `GET …/related_topics` e `GET …/viewpoints/{guid}/selection|coloring|visibility`: esses dados vêm dentro do `GET` do apontamento e do ponto de vista. Referências de documento, arquivos e ligações são **substituídos em bloco** por `PUT` (a BCF usa `POST`/`PUT` por item).
- `PUT …/topics/{guid}` é **parcial** (campos ausentes não mudam), e a permissão é julgada sobre os campos que mudam de fato.
- Ligações entre apontamentos são simétricas: uma linha por par (menor GUID primeiro); quem edita qualquer dos lados refaz a lista daquele apontamento.
- Extensões: `extension` por obra tem só as listas; tipo, status, prioridade, etapa e rótulos só são validados quando mudam.
- Limites: 30 pontos de vista (512 KB cada) e 500 comentários por apontamento; filtro por rótulo examina até 20 000 apontamentos.
- Campos extras do app: `kind` e `pdf_markup` nos pontos de vista; `type`, `comment_guid` e `value` nos eventos (além de `actions[]`).
