# ADR-006 — Leitura e escrita próprias de CSV e XLSX para as trocas de planilha

- **Status:** aceito (2026-12-07)
- **Etapa:** 5.8 (reutilizado na 5.9) · **Nível:** N2

## Contexto
O plano de entregas (5.8) e a troca de metadados (5.9) importam e exportam planilhas. O plano de trabalho sugeria o PhpSpreadsheet (MIT). Requisitos: licença compatível com AGPL-3.0-or-later, o arquivo enviado pelo usuário é **tratado como hostil** (zip bomb, XML com entidades externas, fórmulas), pouca superfície de ataque e nenhuma dependência nativa. O app só troca **tabelas de texto**: sem estilos, gráficos, fórmulas nem várias abas.

## Opções consideradas
1. **`phpoffice/phpspreadsheet`** (MIT): completo, mas grande (milhares de classes), com histórico de CVEs de XXE e XSS e muitos recursos que não usamos (fórmulas, estilos, desenhos); arrasta várias dependências transitivas (`maennchen/zipstream-php`, `markbaker/*`, `psr/simple-cache`…), todas a manter atualizadas e conciliar com a versão de PHP do Nextcloud.
2. **`openspout/openspout`** (MIT): leitura e escrita em fluxo, bem menor, mas ainda uma dependência com leitor de XML próprio a auditar.
3. **Só CSV**: trivial, mas a planilha de uso comum em obra é o Excel (XLSX).
4. **Classes próprias mínimas** (`OCA\BimCde\Spreadsheet\Csv` e `Xlsx`, ~250 linhas no total), apoiadas em `ZipArchive` e `SimpleXML`, que já fazem parte do PHP exigido pelo Nextcloud.

## Decisão
Opção 4.

- **Escrita de XLSX:** uma aba, todas as células como texto embutido (`inlineStr`), nunca fórmulas. Nada que o app exporta pode ser executado pela planilha. No CSV, uma célula de texto que começa com `=`, `+`, `-`, `@`, tab ou CR recebe um apóstrofo na frente (injeção de fórmula, OWASP CSV injection); a leitura devolve o valor original.
- **Leitura de XLSX:** limite de tamanho do arquivo (4 MB) e de cada parte descompactada (20 MB), de número de entradas, de linhas (5001) e de colunas (40); nenhum nome de parte do zip é usado como caminho de disco (os caminhos só procuram dentro do zip e são validados por expressão regular); partes XML com `DOCTYPE`/`ENTITY` são **recusadas** antes de ler e o XML é lido com `LIBXML_NONET`. Lê só a primeira aba; ignora estilos, fórmulas (usa o último valor calculado), imagens e macros; números chegam como o texto do arquivo e datas como número de série do Excel.
- **Leitura de CSV:** aceita vírgula, ponto e vírgula (o padrão do Excel em pt_BR) ou tab, detectados na primeira linha fora de aspas; aceita BOM UTF-8 e arquivos em Windows-1252.

## Consequências
- Sem dependência nova nem licença nova; a superfície de ataque é a que está nas duas classes e nos testes (`tests/Unit/Spreadsheet`).
- **Sem formatação:** as planilhas exportadas são simples (sem larguras de coluna, cabeçalho em negrito ou filtros). Se isso virar requisito, adiciona-se um estilo mínimo ao escritor ou reavalia-se a opção 2.
- **Datas do Excel** (número de série) não são convertidas na leitura; a importação do plano aceita `AAAA-MM-DD` e `DD/MM/AAAA` como texto. Células de data formatadas como data no Excel precisam ser salvas como texto ou usar o CSV (limitação documentada no guia).
- Arquivos `.xls`, `.ods` e XLSX com criptografia não são suportados (a mensagem pede um CSV ou XLSX exportado do plano).
- A mesma implementação serve à troca de metadados (5.9).
