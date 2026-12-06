# Apontamentos

Apontamentos (os "topics" do BCF) registram problemas, dúvidas e solicitações da obra: uma interferência entre viga e
eletroduto, uma cota faltando, uma solicitação de informação. Cada obra tem a sua lista. Os exemplos usam dados
fictícios (obra `OBR1`, usuários `arq1` e `ele1`).

Abra uma obra e escolha a aba **Apontamentos**. Leitores não veem a aba: os apontamentos são para quem produz e
coordena a informação.

![Novo apontamento](../../test-reports/img/3.3-en-new.png)

## Lista e quadro

- **Lista** mostra número, título, situação, tipo, prioridade, responsável e prazo. Clique no título para abrir.
- **Quadro** mostra uma coluna por situação. Use o seletor "Mover para" do cartão para mudar a situação (só onde você
  tem permissão).
- Filtre por situação ou responsável, ligue **Atribuídos a mim** ou busque por título ou número (`OBR1-0007`).

![Quadro](../../test-reports/img/3.3-en-board.png)

## Criar um apontamento

**Novo apontamento** pede título (obrigatório), descrição, tipo, prioridade, responsável e prazo. O número
(`OBR1-0001`, `OBR1-0002`…) é dado pelo servidor e nunca muda. Todos os papéis, menos Leitor, criam apontamentos.

## Quem altera o quê

| Você é | Você pode |
|---|---|
| o autor, a parte fornecedora líder ou o administrador do CDE | editar todos os campos |
| o responsável | mudar só a **situação** |
| qualquer participante, menos Leitor | comentar e adicionar pontos de vista |
| o administrador do CDE | excluir o apontamento |

Os campos que você não pode alterar aparecem desabilitados. O servidor confere cada ação de novo: um botão escondido
nunca é a única proteção.

## Comentários e menções

Escreva o comentário e clique em **Publicar comentário** (ou Ctrl+Enter). Digite `@` e um nome para mencionar um
participante. Os comentários são texto puro: HTML digitado aparece como foi digitado. Você edita os seus comentários;
líderes e administradores podem excluí-los.

![Comentário com menção](../../test-reports/img/3.3-pt-comment.png)

## Histórico

A seção **Histórico** lista quem criou o apontamento, mudou a situação ou o responsável, comentou ou adicionou pontos
de vista, com data e hora. Ela não pode ser editada.

## Arquivos e pontos de vista

As imagens dos pontos de vista aparecem no apontamento. Clique numa imagem 3D para abrir o visualizador nessa vista
(é preciso haver um modelo IFC ligado ao apontamento que você possa ver). Crie pontos de vista 3D no visualizador, na
aba **Apontamentos** do painel lateral (veja o guia do visualizador). As marcações em páginas de PDF são feitas no
visualizador de PDF; clique na miniatura para abrir o PDF na página marcada.

## Exportar para BCF

**Exportar BCF 3.0** e **Exportar BCF 2.1** (acima da lista) baixam os apontamentos da obra como arquivo `.bcfzip`,
que outras ferramentas BIM abrem. A exportação respeita os filtros da lista (situação, responsável) e leva só o que
você tem permissão de ver. Inclui títulos, descrições, situação, prioridade, rótulos, prazos, comentários, arquivos
ligados e os pontos de vista 3D (câmera, elementos selecionados, visibilidade, cores, cortes) com as imagens.

![Botões de exportação](../../test-reports/img/3.6-exportar.png)

O que vale saber:

- As pessoas aparecem no arquivo pelo **e-mail** (ou pelo nome de usuário, se a conta não tem e-mail), como a BCF espera.
- Situação, tipo e prioridade vão como os códigos da obra (`open`, `in_progress`, `clash`...); o arquivo traz a lista
  deles para a ferramenta que recebe mostrá-los como opções.
- A BCF não tem ponto de vista 2D. Uma **marcação em PDF** vai como a imagem dela, uma referência ao PDF (pelo nome) e um
  arquivo extra, `bimcde-pdf-markup.json`, que outras ferramentas ignoram e este app lê de volta na importação.
- A BCF 2.1 limita o campo de visão da câmera a 45–60°; vistas mais abertas são limitadas a essa faixa. Prefira a 3.0.
- O arquivo não leva os modelos nem os documentos, só referências aos nomes deles.
