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
aba **Apontamentos** do painel lateral (veja o guia do visualizador). As marcações em páginas de PDF vêm nas próximas
versões.
