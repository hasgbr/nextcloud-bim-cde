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

## Importar de BCF

**Importar BCF** (acima da lista, para quem pode criar apontamentos) lê um arquivo `.bcfzip` (ou `.bcf`) exportado por outra ferramenta BIM ou por este app
(BCF 2.0, 2.1 e 3.0 são entendidos). Escolha o arquivo e o que fazer quando um apontamento **já existe nesta obra** (mesmo GUID):

- **Ignorá-lo** (padrão): o apontamento existente fica como está.
- **Atualizar os campos e acrescentar os comentários e pontos de vista que faltam**: só nos apontamentos que você pode editar; nada é apagado.
- **Importá-lo de novo como um novo apontamento**: cria uma cópia.

Ao terminar aparece um relatório: quantos apontamentos foram criados, atualizados, ignorados, recusados ou com falha, mais notas e avisos (por exemplo uma situação
que não está na lista da obra, um responsável que não participa da obra ou um ponto de vista cujos dados 3D não puderam ser lidos). Nada se perde em silêncio.

![Relatório da importação](../../test-reports/img/3.7-importar.png)

O que vale saber:

- **Autores**: o arquivo traz e-mails. Eles só são associados aos participantes da obra quando você é o administrador ou o coordenador da obra, ou quando o e-mail é o seu;
  nos demais casos o nome do arquivo é mantido como texto (e exibido assim), para que ninguém pareça ter escrito o que não escreveu. O mesmo vale para o **responsável**.
  Cada apontamento importado tem no histórico a linha "importou este apontamento de um arquivo BCF". Confira o relatório ao importar arquivos de consultores externos: a associação depende do e-mail do perfil de cada pessoa.
- Com "Atualizar os campos", só muda o que o arquivo realmente traz: se ele não tem situação, tipo ou título (ou o valor não está na lista da obra), o atual é mantido, e um apontamento fechado não é reaberto por engano.
- Importações muito grandes são cortadas em limites fixos (50 000 comentários, 10 000 pontos de vista, 10 minutos); o relatório diz o que ficou de fora. Importe o mesmo arquivo de novo com "Ignorá-lo" para continuar.
- Valores fora das listas da obra (tipo, situação, prioridade, rótulos) são ajustados para o código mais próximo ou para o padrão, e o relatório avisa. As listas da obra nunca são alteradas por uma importação.
- Modelos e documentos **não** vão dentro de um arquivo BCF: os arquivos ligados aparecem só pelo nome. Uma marcação de PDF feita por este app só é restaurada se você enxerga aquele PDF.
- Arquivos inseguros (truques de zip, entidades XML, tamanhos absurdos) são recusados com mensagem clara antes de salvar qualquer coisa.

## Notificações

O sino do Nextcloud avisa quando: um apontamento é **atribuído a você**; a **situação** de um apontamento seu (ou que
está com você) muda; alguém **comenta** nele ou **menciona** você (`@seu.usuario`); você é **adicionado** a uma obra ou
tem a participação **encerrada**. A parte fornecedora líder também é avisada de apontamentos novos. Você nunca é avisado
do que você mesmo fez, e leitores não recebem avisos de apontamentos. O texto sai no idioma do seu perfil.

Os mesmos eventos aparecem também no fluxo de **Atividades** (filtro *CDE BIM*) e, se você quiser, por **e-mail**.
Escolha em *Configurações pessoais › Notificações*: atribuições e menções vão por e-mail por padrão; os outros tipos
(mudança de situação, comentários, apontamentos novos, participação) só se você ligar; o lembrete de prazo vai por e-mail por padrão. Os e-mails seguem o resumo
habitual do Activity, no idioma do seu perfil.

### Prazos e o painel

Se um apontamento atribuído a você tem prazo, você é avisado uma vez quando faltam de 1 a 3 dias, uma vez no dia e uma vez
quando o prazo passa, até 7 dias depois (mudar o prazo ou reatribuir o apontamento rearma os avisos; apontamentos
fechados ou resolvidos não geram aviso). O widget
**Meus apontamentos e pendências** do painel do Nextcloud lista os apontamentos abertos atribuídos a você, os atrasados
primeiro, cada um com obra, situação e prazo; clique para abrir.

