# Revisão N3 — etapa 3.2 (API interna de apontamentos)

Data: 2026-12-06 · Revisor: Opus (somente leitura) · Escopo: `BcfController`, `lib/Service/Bcf/*`, `TopicMapper::search`.

**Veredicto:** nenhuma falha crítica ou alta. Autorização (projeto → papel → escopo por apontamento/obra), OData (lista fechada de campos, valores como parâmetros, limites), imagens (tipo pelos bytes, nome por UUID, `nosniff`), texto de comentário (armazenado intacto, só JSON na saída) e limites de taxa foram confirmados lendo o código.

| # | Severidade | Achado | Resolução |
|---|---|---|---|
| 1 | Média | Ligações entre apontamentos eram direcionais: quem editava A criava uma linha que B não conseguia desfazer; excluir A deixava linhas órfãs; o `catch` genérico escondia erros | Cada par é gravado numa ordem fixa (menor GUID primeiro); `deleteAnyDirection` em `setRelated` e na exclusão; sem `catch` genérico. Teste: desligar pelo outro lado, ligar dos dois lados (uma linha), excluir leva a ligação |
| 2 | Média | Respostas grandes por usuário não leitor (até 50 pontos de vista × 1,5 MB; filtro por rótulo carregava 5000 linhas completas; comentários sem teto) | Pontos de vista: 30 por apontamento e 512 KB cada; filtro por rótulo lê só GUID e rótulos (teto 20 000, 400 acima disso) e carrega completos só os da página; comentários: 500 por apontamento |
| 3 | Média | Filtro por rótulo perdia resultados acima de 5000 apontamentos | Idem 2: o filtro agora vê todos (até o teto) e pagina depois; teste de paginação |
| 4 | Baixa-média | Limite de 6 MB do corpo ineficaz (o framework já leu o corpo) | Documentado: o limite real é `post_max_size`/servidor web; a checagem de `Content-Length` fica como segunda barreira |
| 5 | Baixa-média | Operações de "substituir lista" e criação de ponto de vista sem transação; imagem gravada depois da linha | Transação em `setFiles`, `setDocumentReferences`, `setRelated` e na exclusão de ponto de vista; imagem gravada antes da linha e removida se o insert falhar |
| 6 | Baixa | Corrida de GUID do cliente virava 500 | Dentro do `catch` confere `exists()` e responde 409. Nota: GUIDs são únicos globalmente (revelar que existe é irrelevante: exige adivinhar um UUID). **Bug achado ao testar a correção:** um ponto de vista com GUID repetido sobrescrevia e depois apagava a imagem do original (nome vem do GUID); agora o conflito é detectado antes de gravar a imagem |
| 7 | Baixa | Remover um valor das listas da obra quebrava o PUT com o objeto inteiro (valores inalterados eram revalidados) | Tipo, status, prioridade, etapa e rótulos só são validados contra a lista quando mudam. Teste |
| 8 | Baixa | `file_id` de arquivo invisível vazava (só a existência do id) | `file_id: null` com `visible: false` em arquivos, referências e `pdf_markup` |
| 9 | Baixa | Rotas do plano ausentes (`GET files`, `GET document_references`, `GET related_topics`, `…/selection\|coloring\|visibility`); referências de documento por PUT em bloco; PUT parcial | **Desvios registrados** em `docs/bcf-model.md`: os dados já saem no `GET` do apontamento/ponto de vista; ficam para a 3.6 se o export precisar |
