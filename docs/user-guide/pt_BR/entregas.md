# Plano de entregas (TIDP e MIDP)

A aba **Entregas** lista o que cada equipe precisa entregar e quando. Cada linha é um **entregável**: o ID previsto do contêiner (o nome do arquivo sem extensão), um título, a equipe, um marco, a data prevista, o responsável e o **estado-alvo** (*Compartilhado* ou *Publicado*). O plano mestre (MIDP) é a lista inteira; o plano da equipe (TIDP) é a parte de uma equipe.

## Quem vê e quem edita
- O administrador, a parte fornecedora líder e a parte requerente veem o plano inteiro. Líderes e membros de equipe veem só as suas equipes. Leitores não veem a aba.
- O administrador e a parte fornecedora líder editam qualquer equipe; o líder de equipe edita só a sua. Os demais só leem.

## Quando um item está entregue?
Você nunca marca um item como entregue. Ele passa a **Entregue** sozinho quando um contêiner **da mesma equipe** com aquele ID chega ao estado-alvo: *Compartilhado* quando o líder da equipe aprova, *Publicado* quando a parte requerente aceita o pacote. A data mostrada é o dia em que chegou lá pela primeira vez, e o item aparece como *atraso* se foi depois da data prevista. Um item não entregue com a data prevista já vencida fica **Atrasado**; os demais ficam **Pendentes**.

Os cartões no alto e a tabela por marco comparam o que foi previsto com o que foi entregue.

## Incluir e alterar itens
1. Clique em **Adicionar entregável**, preencha **ID do contêiner**, **Título**, **Equipe** e **Estado-alvo** (marco, data prevista e responsável são opcionais) e **Salvar**.
2. O ID precisa seguir a convenção de nomes da obra (veja *Nomes de arquivo*); se não seguir, a mensagem diz qual campo está errado.
3. Use **Editar** ou **Remover** na linha. O mesmo ID pode ser previsto uma vez para *Compartilhado* e outra para *Publicado*, mas não duas vezes para o mesmo estado.

## Exportar
**Exportar CSV** e **Exportar XLSX** baixam o plano que você vê (o nome do arquivo termina em `-MIDP`, ou em `-TIDP-<equipe>` quando você filtra por equipe). Os nomes das colunas seguem o seu idioma.

## Importar uma planilha
1. Exporte o plano, edite (ou acrescente linhas) na sua planilha e salve como CSV ou XLSX. CSV com vírgula ou com ponto e vírgula funcionam.
2. Em **Importar de uma planilha**, escolha o arquivo. A página mostra uma **simulação**: para cada linha, se será criada, atualizada, está sem mudança ou tem erro. Nada é salvo ainda.
3. Se não houver erros, clique em **Aplicar importação**. **Um único erro impede a importação inteira**: corrija as linhas indicadas na tabela e escolha o arquivo de novo.

Dicas: as linhas são identificadas por *ID do contêiner* + *Estado-alvo*. As datas se escrevem `AAAA-MM-DD` (`DD/MM/AAAA` também funciona). Deixe o *Estado-alvo* vazio para *Compartilhado*. Se a coluna de datas virar número, salve as células como texto ou use o CSV. As colunas *Situação* e *Entregue em* são ignoradas na importação.

## Problemas
- *"O ID do contêiner não segue a convenção de nomenclatura…"* Corrija o ID ou peça ao administrador para ajustar a convenção.
- *"Você não pode alterar itens de outra equipe."* O líder de equipe só importa linhas da própria equipe.
- *"Já existe um entregável para … com este estado-alvo."* Edite a linha existente.
