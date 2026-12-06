# Visualizador 3D

O visualizador abre modelos IFC de uma obra no navegador. Este guia cobre as ferramentas do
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
