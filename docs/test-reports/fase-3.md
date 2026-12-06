# Relatório consolidado — Fase 3: apontamentos (BCF)

- **Etapas:** 3.1 a 3.7 · **Ambiente:** Nextcloud 35.0.3 (instância de dev, contas fictícias do seed) · **App:** 0.3.0
- **Fontes:** `docs/test-reports/3.1.md` a `3.7.md`, `docs/research/review-3.2.md`, `review-3.4.md`, `review-3.7.md`, `review-fase-3.md`, `PROGRESS.md`, `CHANGELOG.md`, `LESSONS.md`, `docs/bcf-model.md`, `docs/api.md`.
- **Regra deste documento:** números das etapas vêm dos relatórios de cada uma; os totais do fechamento foram medidos em 2026-12-06 e estão marcados como tal.

## 1. Resumo

- Modelo de dados dos apontamentos (tópicos, comentários, pontos de vista 3D e PDF, arquivos, referências de documento, ligações, extensões por obra e histórico somente inserção), com listas padrão em códigos neutros de idioma (3.1).
- API **interna** (sessão + CSRF, sem acesso externo) no formato JSON da BCF-API 3.0, com filtros OData, bloco `authorization` e validação contra os schemas oficiais (3.2).
- Interface: lista e quadro por situação, filtros, criação, detalhe com comentários, menções e histórico (3.3).
- Pontos de vista 3D: câmera, seleção, visibilidade, cores, cortes e imagem, com conversão Y-up ↔ Z-up e ida e volta exata (3.4).
- Marcações 2D em PDF (pino, retângulo, nuvem, seta, nota) que criam apontamentos com ponto de vista `pdf` (3.5).
- Exportação `.bcfzip` em BCF 3.0 e 2.1, com todo XML validado contra os XSD oficiais (3.6).
- Importação `.bcfzip` (BCF 2.0, 2.1, 3.0) com zip tratado como hostil, política por GUID e relatório; os 71 arquivos de teste oficiais do BCF-XML importam e exportar → importar → exportar dá XML equivalente (3.7).
- Houve três revisões N3 (3.2, 3.4, 3.7) mais a de fim de fase; todos os achados altos e médios foram corrigidos antes do fechamento (seção 5).

## 2. Tabela por etapa

| Etapa | PR | Entrega | Relatório |
|---|---|---|---|
| 3.1 | #31 | Migration (8 tabelas), entidades, mappers, `BcfDefaults`, `docs/bcf-model.md` | [3.1.md](3.1.md) |
| 3.2 | #32 | 20 rotas internas, serviços, `ODataQuery`, contrato com os schemas oficiais | [3.2.md](3.2.md) |
| 3.3 | #33 | Aba Apontamentos (lista, quadro, detalhe, comentários, histórico) | [3.3.md](3.3.md) |
| 3.4 | #34 | Pontos de vista 3D no visualizador e conversão BCF | [3.4.md](3.4.md) |
| 3.5 | #35 | Marcações em PDF e apontamentos a partir do PDF | [3.5.md](3.5.md) |
| 3.6 | #36 | Exportar `.bcfzip` 3.0 e 2.1 | [3.6.md](3.6.md) |
| 3.7 | #37 | Importar `.bcfzip`, leitor seguro, relatório | [3.7.md](3.7.md) |

## 3. Totais no fechamento (medidos em 2026-12-06)

| Suíte | Resultado |
|---|---|
| PHPUnit unit | 328 testes, 1711 asserções, OK |
| Vitest | 134 testes em 23 arquivos, OK |
| PHPUnit server (Nextcloud carregado, suíte completa, 11 min 47 s, medida na 3.7) | 140 testes, 1981 asserções, OK, 2 pulados (cliente de sync e desempenho opcionais, como antes) |
| e2e Playwright | 13 arquivos de especificação, 35 testes; os da fase 3 (`issues`, `viewpoints`, `pdf-markup`, `bcf-export`, `bcf-import`) passam |
| Cobertura das classes obrigatórias | todas ≥ 90 % (`BcfPackage` 92,2 %) |
| Lint (PHP cs, ESLint), Psalm, l10n, `check-private-api`, `forbidden-strings` | OK |

## 4. Decisões de arquitetura da fase

- A API de apontamentos é **interna**: imita a BCF-API 3.0 só no formato (nomes de campos, pontos de vista) para facilitar import/export; só a interface do app a usa (D5). A única rota sem exigir o token CSRF é a da imagem do ponto de vista (leitura; sessão e papel continuam exigidos) porque o `<img>` do navegador não o envia.
- Chave dos apontamentos: `id` autoincremento com `guid` único (desvio de 3.1, registrado no relatório).
- Códigos de situação, tipo e prioridade são neutros de idioma no banco e traduzidos na exibição.
- Importação: o arquivo é dado não confiável. Nada é extraído para o disco, tudo é revalidado pelos mesmos validadores da API, GUIDs de outra obra nunca são tocados, e autoria só vira usuário do Nextcloud para quem gerencia a obra (ou para o próprio e-mail).
- Os XSD oficiais e os casos de teste da buildingSMART (CC BY-ND) **não** são distribuídos nem versionados: scripts em `dev/tools/` os baixam para os testes, com sha256 no manifesto.

## 5. Revisões N3

| Revisão | Resultado | Tratamento |
|---|---|---|
| 3.2 (`review-3.2.md`) | achados de autorização e validação | todos corrigidos na etapa |
| 3.4 (`review-3.4.md`) | 5 achados | todos tratados na etapa |
| 3.7 (`review-3.7.md`) | "não mesclar": 1 alto (limites de zip/XML contornáveis) e 4 médios (DOCTYPE em UTF-16, `overwrite` zerando campos, ligações em apontamentos negados, e-mail como identidade) | todos corrigidos antes do merge, com testes; detalhes em [3.7.md](3.7.md) |
| Fim de fase (`review-fase-3.md`) | ver abaixo | ver abaixo |

REVISAO_FASE_3

## 6. Riscos e pontos incertos

- **Interoperabilidade com ferramentas de terceiros** (BIMcollab, Solibri, BIMvision) não foi testada nesta VM: a verificação é pelos XSD e pelo corpus oficial. Roteiro manual: exportar um apontamento com ponto de vista 3D e abrir o `.bcfzip` na ferramenta; importar na obra um arquivo dela.
- **E-mail do perfil como identidade na importação (R-13):** o Nextcloud não verifica o e-mail do perfil; mitigado (só gestor mapeia autor e responsável, relatório mostra o resultado) e documentado.
- **Importação parcial:** cada apontamento é uma transação; um erro fatal no meio deixa os gravados sem a linha de auditoria `bcf.imported`.
- BCF não tem ponto de vista 2D: marcações de PDF viajam como imagem, referência ao PDF e arquivo extra do app (`bimcde-pdf-markup.json`), que outras ferramentas ignoram.
- Desempenho com 10 000 apontamentos só será medido na 7.1.

## 7. Pendências com o usuário

1. Criar a tag e a release **`v0.3`** (pré-lançamento) em GitHub › Releases, apontando para o commit de fechamento na `main`; o workflow `Release package` anexa `bimcde-0.3.0.tar.gz` e o `.sha256`. A criação de tags e releases é recusada (403) na sessão do agente.
2. Continuam pendentes as releases `v0.1-alpha` (sem arquivos) e `v0.2`: rodar Actions › Release package com cada tag.
3. Opcional: conferir a interoperabilidade com uma ferramenta BCF de terceiros (roteiro acima).
