# Troca de metadados (CSV/XLSX) — etapa 5.9

Atende ao ISO-15 (ABNT PR 1015 §7) na forma **manual**, por arquivo: o registro de documentos da obra sai em CSV ou XLSX e metadados editados fora do app voltam por importação. A via automatizada (API entre CDEs) está fora do escopo da v1 (decisão D5). Não há tabela nova: tudo opera sobre `bimcde_containers`.

## Exportação (registro de documentos)
`GET /api/v1/projects/{id}/metadata/export?format=csv|xlsx` — qualquer participante do fluxo ISO (administrador, parte requerente, parte líder, líder de equipe, membro, leitor); o conteúdo é filtrado **como a lista de contêineres** (`ReviewService::canSeeContainer`): o leitor vê só o que está publicado, os demais veem Compartilhado e Publicado de todas as equipes e o WIP apenas da própria equipe. Não participante: 403.

| Coluna (chave técnica) | Conteúdo |
|---|---|
| ID do contêiner (`container_id`) | nome do arquivo sem extensão |
| Título, Descrição (`title`, `description`) | editáveis na importação |
| Equipe (`team`) | código da equipe |
| Estado, Revisão (`state`, `revision`) | por exemplo *Compartilhado* e `C02` |
| Código de adequação (`suitability`) | código neutro de idioma, editável |
| Adequação (`suitability_label`) | rótulo legível, só exportação |
| Classificação (`classification`) | código, editável |
| Criado em, Atualizado em, Tamanho (bytes), SHA-256, Caminho | só exportação; tamanho, `sha256` e caminho são os da **revisão em vigor** (`approved` se compartilhado, `accepted` se publicado), caminho relativo à pasta da obra |

- **Idioma dos documentos:** cabeçalhos, nomes de estado e códigos de revisão saem no idioma configurado para os **documentos da obra** (`settings.document_language`, ou o do modelo da obra), nunca no de quem exporta, para o mesmo registro não sair com letras diferentes (C01 × S01; R-26).
- **Segurança do arquivo:** nomes de arquivo `<OBRA>-registry.csv|xlsx`, `X-Content-Type-Options: nosniff`; células de texto que parecem fórmula recebem um apóstrofo no CSV e nunca viram fórmula no XLSX (ADR-006).
- Auditoria: `metadata.exported` (formato, linhas, idioma).

## Importação
`POST /api/v1/projects/{id}/metadata/import` com `{format, content, dryRun}` (`content` em base64 para XLSX; `dryRun` é **verdadeiro por padrão**).

- **Só o administrador** da obra (403 para os demais) e **só em obra ativa** (409 se encerrada).
- Atualiza **título** (até 255), **descrição** (até 2000), **código de adequação** e **classificação** de contêineres que **já existem**, identificados pelo ID. Não cria contêineres, não muda estado, revisão, arquivo nem as colunas só de exportação (ignoradas, mesmo editadas).
- **Colunas ausentes ficam como estão**; **célula vazia limpa** o campo. O arquivo precisa da coluna do ID e de pelo menos uma coluna editável.
- Cabeçalhos aceitos: a chave técnica, o nome em inglês, o nome no idioma dos documentos da obra e o no idioma de quem importa.
- Validações por linha: contêiner inexistente, ID repetido no arquivo, adequação que não existe ou não vale para o estado do contêiner (códigos de compartilhado × publicado; arquivado aceita os dois), classificação fora da tabela da obra (quando a obra importou uma tabela) ou com mais de 64 caracteres, textos acima do limite.
- **Simulação antes de aplicar:** a resposta traz, por linha, `update` (com `changes[]` = campo, de, para), `unchanged` ou `error` (com mensagens). Contadores `changed`, `unchanged`, `errors`.
- **Tudo ou nada:** com qualquer erro nada é aplicado (`applied: false`); sem erros, tudo é gravado numa transação e `updated_at`/`updated_by` dos contêineres alterados são atualizados.
- Limites: 4 MB de arquivo (6 MB de corpo; 413 acima), 5000 linhas, 40 colunas; 30 importações e 60 exportações por hora por usuário.
- Auditoria: `metadata.imported` só quando algo mudou (número de contêineres, até 100 IDs e os campos alterados).

## Interação com o fluxo de revisão
Os metadados do contêiner são copiados da **revisão pendente** para o contêiner **na aprovação** (5.3). Uma importação feita enquanto há uma revisão pendente é sobrescrita por esses metadados quando ela for aprovada. Edite, então, depois da decisão (ou rejeite e reenvie a revisão com os valores certos). A importação não grava em `container_revisions`: o histórico imutável não muda.

## Limitações e adiados
- Só contêineres existentes; criação em massa (por exemplo, a partir do plano de entregas) não está prevista.
- Não há notificação aos membros quando metadados mudam.
- A via automatizada entre CDEs (API) segue adiada (D5).
