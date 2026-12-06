# Visualizador

O visualizador abre modelos IFC, PDFs e imagens de uma obra no navegador. Este guia cobre as ferramentas do
visualizador 3D (navegação, propriedades, árvore, ocultar/isolar, cortes, medições e vários
modelos ao mesmo tempo). Os exemplos usam dados fictícios (obra `OBR1`, usuário `arq1`).

Abra em `/apps/bimcde/viewer?project=OBR1&files=<id do arquivo>`. Os ids de arquivo podem ser
separados por vírgula para abrir vários modelos juntos. Só abrem os arquivos que você já enxerga
no Nextcloud; qualquer outro responde "não encontrado".

![Visualizador com o painel de propriedades](../../test-reports/img/2.3-propriedades.png)

## Barra de ferramentas

| Botão | O que faz |
|---|---|
| **Enquadrar tudo** | Enquadra todos os modelos carregados. |
| **Vistas** | Vistas padrão: superior, inferior, frontal, traseira, esquerda, direita e isométrica. O primeiro modelo abre em isométrica. |
| **Perspectiva / Ortográfica** | Alterna a projeção da câmera. |
| **Ocultar** / **Isolar** / **Mostrar tudo** | Ocultam os elementos selecionados, mostram só eles ou trazem tudo de volta. |
| **Distância** / **Área** / **Volume** | Medições (veja abaixo). |

Navegação: arraste para orbitar, arraste com o botão direito (ou Shift) para deslocar e use a
roda para aproximar.

## Selecionar e ler propriedades

Clique num elemento para selecioná-lo (destaque amarelo). **Ctrl** ou **Shift** + clique soma à
seleção; clicar numa área vazia limpa. A aba **Propriedades** mostra o nome, a categoria, o
**GlobalId**, os atributos do IFC e os conjuntos de propriedades (Psets) do último elemento
selecionado.

## Árvore

A aba **Árvore** mostra Projeto › Terreno › Edifício › Pavimento e, dentro de cada pavimento, os
elementos agrupados por tipo. Clique num nome para selecionar o ramo. O olho oculta ou mostra o
ramo inteiro e fica em estado intermediário quando só parte dele está oculta.

## Cortes

Na aba **Cortes**, adicione um **Corte horizontal** (planta) ou um **Corte vertical** em X ou Z.
O controle desliza o plano e **Manter o outro lado** inverte o lado que fica visível. Pode haver
quantos cortes você precisar.

![Corte horizontal](../../test-reports/img/2.3-corte.png)

## Apontamentos e pontos de vista

Quando o arquivo pertence a uma obra, a aba **Apontamentos** lista os apontamentos da obra. Digite um título e
escolha **Novo apontamento desta vista** para criar um apontamento que lembra o que você está vendo: a câmera, os
elementos selecionados, o que está oculto, as cores e os cortes, mais uma imagem. O apontamento fica ligado aos
modelos abertos.

![Painel de apontamentos](../../test-reports/img/3.4-painel.png)

Abra um apontamento na lista e clique em uma das miniaturas para restaurar a vista; **Adicionar a vista atual**
inclui outro ponto de vista num apontamento que já existe. As mesmas miniaturas na aba **Apontamentos** da obra abrem
o visualizador direto na vista gravada. Se um ponto de vista citar elementos que não estão nos modelos carregados, ou
cortes que não são alinhados a um eixo, o painel avisa e restaura o restante.

![Vista restaurada](../../test-reports/img/3.4-reaberto.png)

## Marcar um PDF

Quando o PDF pertence a uma obra, a barra de ferramentas ganha um segundo grupo de ferramentas e o painel
**Apontamentos** abre ao lado da página. Escolha a ferramenta e desenhe na página:

| Ferramenta | Como usar |
|---|---|
| **Pino** | Clique onde está o problema. |
| **Retângulo**, **Nuvem** | Arraste uma caixa em volta da área. |
| **Seta** | Arraste da cauda até a ponta. |
| **Nota** | Digite o texto na caixa ao lado do botão, escolha **Nota** e clique onde ele deve ficar. |

O seletor de cor define a cor das próximas formas; **Desfazer** remove a última e **Limpar marcação** remove
todas. As marcas continuam no lugar quando você aproxima, afasta ou gira a vista.

![PDF marcado](../../test-reports/img/3.5-marcacao.png)

Digite um título e escolha **Novo apontamento desta marcação**: o apontamento guarda a página, as formas, uma
imagem da área marcada e a referência ao PDF. Abra um apontamento no painel e clique na miniatura para voltar à
mesma página com as mesmas marcas; o link da aba **Apontamentos** da obra faz o mesmo.

![Painel de apontamentos no PDF](../../test-reports/img/3.5-painel.png)

Uma marcação pertence sempre a um arquivo: abri-la a partir de outro PDF mostra um aviso em vez de desenhar.
A BCF não tem ponto de vista 2D; na exportação de apontamentos (etapa 3.6) a marcação do PDF vai como imagem,
referência ao documento e arquivo extra.

## Medições

- **Distância:** clique em dois pontos do modelo.
- **Área:** clique nos cantos (pelo menos três) e use **Concluir área**.
- **Volume:** selecione elementos e use **Volume**; aparece o volume total da seleção.

Os resultados ficam na aba **Medições**, em metros, metros quadrados e metros cúbicos. Clique na
ferramenta de novo para desligá-la.

![Medições](../../test-reports/img/2.3-medicao.png)

## Vários modelos (federação)

A aba **Modelos** lista os modelos IFC da obra que **você** pode ver: as áreas Compartilhado e
Publicado e o Em andamento da sua equipe. Marque um modelo para carregá-lo e desmarque para
removê-lo. A árvore passa a ter um ramo por modelo.

![Federação](../../test-reports/img/2.3-federacao.png)

Modelos em andamento de outras equipes nunca aparecem na lista.

## PDF e imagens

Quando o arquivo aberto é **PDF**, **PNG** ou **JPG**, o visualizador passa para o modo documento
(o motor 3D nem é carregado). A abertura é a mesma: `/apps/bimcde/viewer?project=OBR1&files=<id do arquivo>`.

![Visualizador de PDF](../../test-reports/img/2.4-pdf.png)

| Botão | O que faz |
|---|---|
| **Miniaturas** | Mostra uma faixa com todas as páginas; clique em uma para ir até ela. |
| **Página anterior** / **Próxima página** / caixa de página | Navega entre as páginas. |
| **Aproximar** / **Afastar** / **Ajustar à largura** | Zoom de 25% a 500%. A primeira vista ajusta a página à largura. |
| **Girar** | Gira a vista de 90° em 90°. O documento não é alterado. |
| Caixa de busca | Digite uma palavra e tecle Enter. Maiúsculas e acentos são ignorados ("terreo" acha "TÉRREO"). O visualizador vai à primeira página com resultado e destaca o texto; **Próxima ocorrência** e **Ocorrência anterior** percorrem as páginas que o contêm. |

As imagens abrem no mesmo modo, com zoom e rotação (sem páginas nem busca).

![Busca em um PDF](../../test-reports/img/2.4-pdf-busca.png)

## Comparar duas revisões

Abra dois PDFs juntos (`files=<id da revisão 1>,<id da revisão 2>`) e aparece o botão
**Comparar revisões**. Ele mostra a página atual dos dois arquivos numa só vista:

- **Diferença:** o que é igual fica branco e o que mudou é desenhado em preto.
- **Sobreposição:** a segunda revisão sobre a primeira, com um controle de opacidade.

![Comparação de revisões](../../test-reports/img/2.4-comparacao.png)

A comparação ajusta a segunda revisão à largura da primeira, página a página.

## Abrir o visualizador

Você não precisa digitar o endereço:

- **Pelo app Arquivos:** abra o menu **⋯** de um arquivo IFC, PDF, PNG ou JPG que esteja dentro de
  uma obra (na pasta `CDE`) e escolha **Abrir no visualizador BIM**. Ele abre em uma nova aba. A
  opção não aparece para outros tipos de arquivo nem para arquivos fora de uma obra.
- **Pela página da obra:** clique em **Abrir modelo federado**. O visualizador abre com a lista de
  modelos da obra que você pode ver (aba **Modelos**); marque os que quer carregar juntos.

![Abrir no visualizador BIM no menu do Arquivos](../../test-reports/img/2.5-acao-files.png)
