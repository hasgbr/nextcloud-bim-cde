# Convenção de nomenclatura e classificação

Etapa 5.2. Referências: ISO 19650-2 §5.1.7 a/b (ID do contêiner formado por campos com códigos acordados) e ABNT PR 1015 §5.2. Paráfrase; o texto das normas não está no repositório.

## ID do contêiner = nome do arquivo
O nome do arquivo (sem a extensão) é dividido por um **delimitador** (`-` ou `_`) em **campos**, na ordem definida pela obra. Revisão e versão **nunca** entram no nome (ver `docs/container-model.md`).

Convenção padrão, com o código da obra: `Obra-Originador-Volume-Nível-Tipo-Disciplina-Número`, por exemplo `OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc`. As listas de códigos do padrão (tipo e disciplina) são originais do projeto e a obra as edita.

## Regra de cada campo
Uma de duas (nunca expressão regular livre: um padrão escrito por quem administra a obra rodaria no servidor a cada arquivo, com risco de negação de serviço):
- **lista de códigos**: o valor tem de ser exatamente um deles (maiúsculas e minúsculas contam);
- **conjunto de caracteres** (`digits`, `letters`, `upper_alnum`, `alnum`) com comprimento entre `min` e `max`.

Campos obrigatórios e opcionais: um campo opcional só pode faltar no **fim** do nome. Os códigos só têm letras e dígitos e não contêm o delimitador (senão partiriam o nome em campos a mais).

## Validação (`NamingValidator`)
PHP puro. Lê o nome sem a extensão (só o último `.xxx` de até 8 letras ou dígitos), divide, compara campo a campo e devolve **todos** os problemas de uma vez: campo faltando, valor inválido, partes a mais, nome vazio. `NamingMessages` monta a mensagem no idioma de quem lê, com o rótulo do campo em pt_BR ou inglês definido pela obra. A validação roda **ao enviar para revisão** (bloqueante, etapa 5.3); a tela "Nomes de arquivo" permite conferir um nome a qualquer momento.

Ficou para depois, por ser opcional no plano: o aviso (sem bloquear) ao gravar um arquivo no WIP, via `NodeWrittenEvent`.

## Onde fica
Em `settings['naming']` da obra (`delimiter` e `fields[]`, neutro de idioma). Configuração inválida ou adulterada volta ao padrão em vez de recusar todos os arquivos. Mudanças são auditadas (`naming.changed`).

## Classificação
Tabela por obra (`bimcde_classifications`: código, descrição), importada de CSV `codigo;descricao` (o separador `;`, tabulação ou vírgula é detectado; cabeçalho opcional; UTF-8, com ou sem BOM). O conteúdo é de quem administra a obra (por exemplo, a classificação brasileira da construção): **o app não traz tabela**. A importação substitui a tabela inteira, tudo ou nada: qualquer linha inválida (vazia, código ou descrição longos, caractere de controle, código repetido) cancela e o relatório diz a linha. Limites: 2 MB, 20 000 linhas, 10 importações por hora por usuário. A busca (código ou descrição) serve ao seletor de classificação do contêiner (5.4).
