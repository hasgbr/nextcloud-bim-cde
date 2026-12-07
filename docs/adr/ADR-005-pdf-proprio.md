# ADR-005 — Gerador de PDF próprio e mínimo para o relatório do pacote

- **Status:** aceito (2026-12-07)
- **Etapa:** 5.5 · **Nível:** N3

## Contexto
O relatório do pacote (GRD/transmittal) é um PDF com tabelas de texto: itens, revisões, checksums e decisões. O plano sugeria uma biblioteca (`tecnickcom/tcpdf`, LGPL) e pedia uma decisão registrada. Requisitos: licença compatível com AGPL-3.0-or-later, sem dependência nativa, saída **determinística** (o mesmo pacote gera o mesmo arquivo, o que permite comparar e conferir), testável com `pdftotext`, e pouca superfície de ataque (o conteúdo vem de títulos e comentários digitados por usuários).

## Opções consideradas
1. **`tecnickcom/tcpdf`** (LGPL-3.0): completo (fontes, imagens, Unicode), mas grande (dezenas de milhares de linhas), com histórico de CVEs e com recursos que não usamos (HTML, imagens, assinatura); inclui geração de data/ID aleatório que torna a saída não determinística sem ajustes.
2. **`dompdf`/`mpdf`**: renderizam HTML; mais código ainda, e HTML de entrada com conteúdo de usuário é um vetor de injeção a evitar.
3. **Gerar a partir de um `.docx`/LibreOffice**: dependência de binário externo no servidor.
4. **Escritor próprio mínimo** (`OCA\BimCde\Pdf\SimplePdf`, ~220 linhas): objetos PDF 1.4, A4, fontes padrão Courier e Courier-Bold (não embutidas), WinAnsi, quebra de linha por colunas, paginação e rodapé "página n / N".

## Decisão
Opção 4. O relatório é um documento tabular de texto: o escritor cabe em uma classe, não adiciona dependência nem licença, é determinístico (sem data de criação variável nem ID aleatório) e o texto é escapado em um único ponto (`escape`/`encode`), sem interpretar nada do que o usuário digitou.

## Consequências
- **Só WinAnsi** (português, inglês e a maioria das línguas ocidentais). Caracteres fora disso viram `?` no PDF; o dado original continua intacto no banco e na tela. Se um dia forem exigidos outros alfabetos, esta decisão é revista (fonte embutida ou biblioteca).
- Sem imagens, links, cores ou fontes proporcionais. A aparência é a de um relatório técnico em fonte monoespaçada.
- Manutenção do código fica conosco; mitigada pelo tamanho e por testes (`PackageApiTest::testTheTransmittalListsEveryIdWithTheirChecksums`, que extrai o texto com `pdftotext`).
- Limite de itens por pacote (200) mantém o tamanho do PDF e o uso de memória previsíveis.
