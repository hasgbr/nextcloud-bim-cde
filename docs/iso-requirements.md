# Requisitos das normas → onde são atendidos

> Paráfrases curtas com referência à cláusula. **Não** copiar texto das normas (são licenciadas).
> Coluna "Teste que comprova" é preenchida à medida que as etapas são concluídas.

| ID | Fonte | Requisito (paráfrase) | Onde é atendido | Teste que comprova |
|---|---|---|---|---|
| ISO-01 | 19650-2 §5.1.7 a/b; PR 1015 §5.2 | Cada contêiner tem um ID único (nome do arquivo) formado por campos separados por delimitador. Cada campo usa uma lista de códigos acordada e documentada. | Etapa 5.2 (convenção de nomenclatura) | — |
| ISO-02 | 19650-2 §5.1.7 c; 19650-1 §12.1; PR 1015 §5.2 | Atributos do contêiner: estado/adequação, revisão e classificação (NBR ISO 12006-2 / NBR 15965). | Etapa 5.1 (metadados) | — |
| ISO-03 | 19650-2 §5.1.7 d/e | O contêiner transita entre estados. Cada transição registra o usuário e a data. | Etapas 5.3 e 5.4 (máquina de estados + histórico imutável) | `ReviewApiTest` (revisão registra usuário e data; `container_revisions` só de inserção); `ContainerHistoryApiTest` (linha do tempo, idioma, visibilidade, tags) |
| ISO-04 | 19650-2 §5.1.7 f; 19650-5 | Acesso controlado no nível do contêiner. | Fase 1 (shares nativos + máscara) e etapa 5.4 | Parcial: `ProjectCreationTest` (acesso por papel e equipe; encerrar participação retira o acesso) |
| ISO-05 | 19650-1 §12.2; 19650-4 §5.4.4 | O conteúdo **Em andamento** não fica visível a outras equipes de tarefa. Só o provedor modifica o WIP. | Etapa 1.3 (WIP fora da árvore compartilhada, share só para a equipe) | `ProjectCreationTest::testAccessMatrixOverWebDav` (arq1 não vê o WIP de ELE; leitor e externo não veem WIP) |
| ISO-06 | 19650-1 §12.4 | **Compartilhado** é visível a quem tem permissão e não é editável. Para editar, volta ao WIP e é reemitido. | Etapas 1.3 (área compartilhada somente leitura) e 5.3 | `ReviewApiTest` (aprovação grava o arquivo em `01_COMPARTILHADO` pela conta de serviço; retirar volta ao WIP sem apagar a revisão); `ProjectCreationTest::testAccessMatrixOverWebDav` (PUT/MKCOL/DELETE → 403 em `01_COMPARTILHADO`); `nextcloudcmd` no relatório 1.3 |
| ISO-07 | 19650-1 §12.3; 19650-2 §5.6.3–5.6.4; 19650-4 §6.1 | **Decisão A**: verificação de QA (conformidade) e depois revisão/aprovação pela própria equipe antes de compartilhar. Uma rejeição registra o motivo e as alterações requeridas. | Etapa 5.3 | `ReviewApiTest` (aprovar/rejeitar com motivo e alterações, autor ≠ aprovador, conteúdo congelado); `reviews.spec.ts` |
| ISO-08 | 19650-1 §12.5; 19650-2 §5.7.1–5.7.4; 19650-4 §6.2 | **Decisão B**: autorização pela parte fornecedora líder e depois aceitação pela parte requerente. Recomenda-se decidir o conjunto (pacote) inteiro, não itens isolados. | Etapa 5.5 (pacotes de entrega) | `PackageApiTest` (pacote decidido por inteiro, papéis por fase, rejeição libera tudo, publicado anterior arquivado, arquivo adulterado bloqueia, fila e retomada); `packages.spec.ts` |
| ISO-09 | 19650-1 §12.7; PR 1015 §6.2 | **Arquivado** guarda o histórico completo e permite auditoria. Qualquer contêiner pode ser arquivado. Arquivado é somente leitura. | Etapas 5.3 e 5.6 | — |
| ISO-10 | PR 1015 Tab. 1 | Códigos de estado: **E** Em andamento, **C** Compartilhado, **P** Publicado, **A** Arquivado (com descrição de uso e valor contratual). No app, letras e nomes seguem o idioma da interface (en: W/S/P/A); a PR 1015 define a forma pt_BR. | Etapa 5.1 | — |
| ISO-11 | PR 1015 §6.1, §6.3 (Fig. 7) | Revisão = letra do estado (no idioma da interface) + 2 dígitos (pt C01/P01; en S01/P01). Versão de WIP = revisão-alvo + `.NN` (C01.01, C01.02…). Revisão e versão **não** entram no nome do arquivo; o nome permanece estável. | Etapa 5.1 | — |
| ISO-12 | 19650-4 §5.4; PR 1015 §4.2 | Apontamentos e riscos identificados na revisão são documentados e alocados (pode ser via BCF). | Fase 3 + ligação na etapa 5.3 | — |
| ISO-13 | 19650-4 §7 | Critérios de revisão: CDE (nome e metadados), conformidade (esquema/formato), continuidade, comunicação (tamanho e checksum), consistência e completude. | Etapa 5.7 (checklist + verificações automáticas) | — |
| ISO-14 | 19650-2 §5.4.4–5.4.5 | TIDP/MIDP: plano de entregas por equipe e consolidado, com datas-marco. | Etapa 5.8 | — |
| ISO-15 | PR 1015 §7 | Troca de metadados entre CDEs, manual (CSV/XLSX) ou automatizada (API). | Etapa 5.9 (manual por arquivo; a via automatizada por API fica adiada) | — |
| ISO-16 | 19650-5 §9.2.8 e outros | Revogar acessos ao fim da participação, trilha de auditoria e projeto sensível. | Etapas 1.9 e 5.10 | — |
| ISO-17 | PR 1015 Tab. 2 | Funcionalidades desejáveis: pastas e permissões, usuários/funções/empresas, notificações, viewer IFC com navegação, cortes, medidas, propriedades e federação, viewer de PDF/imagem, BCF import/export, histórico, relatórios, acesso móvel, APIs. | Fases 1–6 | — |

