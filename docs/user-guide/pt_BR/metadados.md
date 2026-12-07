# Troca de metadados

A aba **Metadados** permite levar o registro de documentos da obra para uma planilha e, para o administrador, trazer de volta metadados editados. É a forma manual de trocar metadados entre CDEs descrita na ABNT PR 1015.

## Exportar o registro
Use **Exportar CSV** ou **Exportar XLSX**. O arquivo lista todos os contêineres que você pode ver: ID, título, descrição, equipe, estado, revisão, código e rótulo de adequação, classificação, datas, tamanho, checksum SHA-256 e caminho.

- O leitor vê só o que está publicado; os demais veem os contêineres Compartilhados e Publicados de todas as equipes e o Em andamento da própria equipe.
- Os nomes de estado e os códigos de revisão saem no idioma dos **documentos da obra**, e não no seu, para o mesmo registro ficar igual para todos (por exemplo `C01` numa obra em português, `S01` numa em inglês).

## Importar metadados (administrador)
1. Exporte o registro, edite as colunas **Título**, **Descrição**, **Código de adequação** ou **Classificação** e salve em CSV ou XLSX. Não altere o ID do contêiner.
2. Em **Importar metadados**, escolha o arquivo. A página mostra uma **simulação**: para cada linha, o que vai mudar (antes → depois), o que não muda e o que tem erro. Nada é salvo ainda.
3. Se não há erros, use **Aplicar importação**. **Um único erro interrompe a importação inteira**: corrija as linhas indicadas na tabela e escolha o arquivo de novo.

O que é bom saber:
- Os contêineres são identificados pelo ID. Uma linha com ID que não existe é erro: esta ferramenta nunca cria contêineres.
- Uma coluna que não está no arquivo fica como está; uma **célula vazia limpa** o campo.
- Estado, revisão, checksum, tamanho, caminho e datas são só para leitura. Se você os editar, serão ignorados.
- O código de adequação precisa existir na obra e servir ao estado do contêiner (por exemplo, *Para coordenação* num contêiner Compartilhado). A classificação precisa estar na tabela da obra, quando uma foi importada.
- Se um contêiner aguarda decisão de revisão, a aprovação posterior sobrescreve os metadados com os que foram enviados na revisão. Importe depois da decisão.
- A aba é só de leitura para quem não é administrador, e nada pode ser importado depois que a obra é encerrada.

## Problemas
- *"Falta no arquivo uma coluna obrigatória: ID do contêiner."* Mantenha a primeira coluna do arquivo exportado.
- *"Não há contêiner … nesta obra."* Confira o ID e se a linha não veio de outra obra.
- *"O código de adequação … não existe ou não vale para este contêiner."* Use o código (a segunda coluna de adequação), e não o rótulo.
