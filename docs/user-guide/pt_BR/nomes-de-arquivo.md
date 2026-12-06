# Nomes de arquivo e classificação

Cada documento de uma obra tem um **nome** único que o identifica. O nome é formado por **campos** separados por um delimitador (por exemplo `OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc`): obra, originador, volume, nível, tipo, disciplina e número. Cada obra decide os próprios campos e os códigos aceitos. A revisão (C01, P02…) **não** faz parte do nome: o nome continua o mesmo e a revisão aparece ao lado.

Abra a obra e escolha **Nomes de arquivo**.

## Todos os participantes
- Leem a convenção: a ordem dos campos, o que cada um aceita e um nome de exemplo.
- **Conferir um nome de arquivo**: digite ou cole um nome e use **Conferir**. A página lista todos os problemas de uma vez ("Campo "Tipo": "XX" não é um código aceito…"), no seu idioma. Um nome que segue a convenção mostra uma confirmação.
- Buscam na **tabela de classificação** da obra por código ou descrição.

## Administradores da obra
- **Editar a convenção**: mudam o delimitador (`-` ou `_`), os rótulos (português e inglês), se o campo é obrigatório e a regra dele: uma lista de códigos aceitos (um por linha) **ou** uma regra de caracteres (dígitos, letras, letras maiúsculas e dígitos, letras e dígitos) com comprimento mínimo e máximo. Use as setas para reordenar os campos e **Salvar convenção**. Campos opcionais só podem ficar de fora no fim do nome.
- **Importar a tabela de classificação** de um arquivo CSV com as colunas `código;descrição` (UTF-8; a primeira linha pode ser um cabeçalho). Importar **substitui a tabela inteira**; se alguma linha estiver errada, nada muda e a página diz qual linha corrigir. O aplicativo não traz tabela de classificação: use a que a obra adota.

As mudanças na convenção e as importações ficam na auditoria da obra. O nome é conferido quando um arquivo é enviado para revisão; um nome fora da convenção bloqueia o envio e a mensagem diz qual campo está errado.
