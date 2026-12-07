# Plano de entregas (TIDP/MIDP) — etapa 5.8

Atende ao ISO-14 (ISO 19650-2 §5.4.4–5.4.5): o **TIDP** é o plano de cada equipe de tarefa e o **MIDP** é o consolidado da obra. O plano não executa nada: ele **declara o que será entregue e quando**, e o app compara com o que o fluxo (revisão e pacotes) de fato produziu.

## Modelo
Tabela `bimcde_deliverables` (migration `Version000505Date20261219000000`):

| Campo | Observação |
|---|---|
| `container_code` | ID previsto do contêiner = nome do arquivo **sem extensão**; validado pela convenção de nomenclatura da obra (5.2) |
| `title` | até 255 caracteres |
| `team_id` | equipe responsável |
| `milestone` | marco (texto livre, até 120) |
| `due_date` | `AAAA-MM-DD` (a importação também aceita `DD/MM/AAAA`) |
| `responsible` | texto livre, até 64 (nome ou usuário) |
| `target_state` | `shared` (compartilhado) ou `published` (publicado) |

Chave única `(project_id, container_code, target_state)`: o mesmo ID pode ser previsto uma vez para compartilhar e outra para publicar. No máximo 5000 itens por obra.

## Situação calculada (ninguém marca "entregue")
- **Entregue:** existe um contêiner **da mesma equipe** com aquele ID e uma decisão registrada que leva ao estado-alvo: `approved` para compartilhado (decisão A, 5.3), `accepted` para publicado (decisão B, 5.5). A data de entrega é a da **primeira** decisão desse tipo (`firstByDecision`), em UTC. Um contêiner de outra equipe com o mesmo ID **não** entrega o item.
- **Atrasado:** não entregue e `due_date` anterior a hoje (UTC).
- **Pendente:** os demais.
- **Entregue com atraso** (`late`): a data de entrega é posterior à data prevista; é indicador, não uma situação à parte.

Indicadores: total e, por marco e por equipe, `total`, `delivered`, `late`, `overdue`, `pending`.

## Quem vê e quem edita
| Papel | Vê | Edita / importa |
|---|---|---|
| `admin`, `lead` | o plano inteiro (MIDP) | qualquer equipe |
| `appointing` | o plano inteiro (MIDP) | não |
| `team_lead` | as suas equipes (TIDP) | só as equipes em que é líder |
| `team_member` | as suas equipes (TIDP) | não |
| `reader`, não participante | não (403) | não |

Obras em modo legado não usam o plano (a aba só aparece em obras ISO).

## Troca por planilha
Exportação: `CSV` (UTF-8 com BOM, vírgula) ou `XLSX`, com o plano que o usuário vê (MIDP) ou de uma equipe (`team=<código>`, TIDP). Nomes de arquivo `<OBRA>-MIDP.<ext>` e `<OBRA>-TIDP-<EQUIPE>.<ext>`. Colunas: ID do contêiner, título, equipe (código), marco, data prevista, responsável, estado-alvo, situação, entregue em. Os cabeçalhos saem no idioma de quem exporta; a importação aceita os nomes em inglês, no idioma de quem importa e as chaves técnicas (`container_id`, `title`, `team`, `milestone`, `due_date`, `responsible`, `target_state`). `situação` e `entregue em` são só de exportação e ignoradas na importação.

Importação (`POST …/deliverables/import`): CSV (vírgula, ponto e vírgula ou tab; UTF-8 ou Windows-1252) ou XLSX (em base64 no corpo JSON). Cada linha é identificada por (ID, estado-alvo): cria, atualiza ou não muda. Estado-alvo vazio = compartilhado; aceita `shared`/`published`, `Compartilhado`/`Publicado` e as letras `C`, `S` e `P`.

- **Simulação antes de aplicar** (`dryRun`, padrão): devolve linha a linha o que aconteceria e as mensagens de erro, sem gravar nada.
- **Tudo ou nada:** se qualquer linha tem erro (ID fora da convenção, equipe inexistente, data inválida, linha repetida, equipe que o usuário não edita), **nada é aplicado**.
- Limites: 4 MB, 5000 linhas, 40 colunas; 30 importações por hora por usuário.
- Segurança dos arquivos: ver o [ADR-006](adr/ADR-006-planilhas-proprias.md) (XML com `DOCTYPE` recusado, limites contra zip bomb, fórmulas nunca gravadas e células de texto que parecem fórmula recebem um apóstrofo na escrita).

## Auditoria
`deliverable.created`, `deliverable.updated`, `deliverable.deleted`, `deliverable.imported` (contagens) e `deliverable.exported` (formato e número de linhas).

## Limitações e adiados
- O alerta de prazo **D-3** e o widget do Dashboard ainda não usam o plano de entregas (os prazos continuam sendo os dos apontamentos).
- Datas do Excel guardadas como número de série (célula formatada como data) não são convertidas: salve a coluna como texto ou use o CSV.
- O responsável é texto livre; não há vínculo com usuários do Nextcloud nem notificação ao responsável.
- Sem pré-visualização por equipe nos indicadores além da tabela por marco e dos cartões.
