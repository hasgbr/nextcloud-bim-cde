# Obras

Este guia explica a tela de obras: criar uma obra, cadastrar equipes e membros, conferir as
permissões e consultar a auditoria. Os exemplos usam dados fictícios (obra `OBR1`, equipe `ELE`,
usuários `gestor1` e `ele1`).

> Quem não é administrador do CDE numa obra vê só as abas que ele pode usar. As regras de cada
> tela estão em [`docs/api.md`](../../api.md) e [`docs/permissions.md`](../../permissions.md).

## Criar uma obra

O botão **Nova obra** só aparece para quem pode criar obras: administradores do Nextcloud e
membros de um grupo listado na configuração `project_creators` (ver o guia do administrador).

O assistente tem cinco passos:

1. **Dados:** código (2 a 16 letras maiúsculas, dígitos ou hífens), nome e descrição.
2. **Estrutura:** mostra as pastas que serão criadas a partir do modelo.
3. **Equipes:** equipes da obra, com código e nome. Uma equipe extra (por exemplo, `MEC`) pode ser criada junto com a obra.
4. **Membros:** quem entra na obra e com qual papel.
5. **Revisão:** resumo antes de criar.

![Assistente de nova obra, passo Dados](../../test-reports/img/1.7-pt-wizard-dados.png)

A criação chama a API em sequência. Se uma chamada falhar no meio, a interface leva você para a
obra e avisa o que não foi concluído.

Quem cria a obra entra como **Administrador do CDE**.

## Equipes

A aba **Equipes** lista as equipes da obra. Em obra ISO, só o administrador da obra vê o
formulário para adicionar equipe. Obra legada não aceita equipe nova.

![Assistente de nova obra, passo Equipes](../../test-reports/img/1.7-pt-wizard-equipes.png)

## Membros

A aba **Membros** mostra a tabela de participações ativas. Use a opção **Mostrar participações
encerradas** para ver o histórico (só administradores veem essas linhas).

- **Adicionar:** o formulário busca contas e grupos do Nextcloud. Escolha o papel e, para papéis
  de equipe, a equipe. A busca do Nextcloud nunca mostra a sua própria conta; para entrar numa
  equipe, use **Adicionar a mim mesmo** (ou digite o seu nome: o app põe a sua conta no topo, com
  "Você"). Contas desativadas não aparecem na busca.
- **Encerrar:** pede um motivo obrigatório (por exemplo, "fim do contrato"). A participação não é
  apagada; fica no histórico. A **última** participação de administrador da obra não pode ser
  encerrada: adicione outro administrador antes. Contas desativadas não contam como administrador.

![Aba Membros](../../test-reports/img/1.7-pt-membros.png)

## Permissões e simulador

A aba **Permissões** depende do tipo da obra:

- **Obra ISO:** matriz de papel × área. Cada célula mostra o que o papel pode fazer naquela área,
  conforme os compartilhamentos do próprio app. O **administrador da obra** muda as células que
  têm uma lista (sem acesso, leitura, leitura e escrita). Gestão e Referência mudam na hora. Em
  Compartilhado, Publicado, Arquivado e no WIP das outras equipes aparece um alerta, e a mudança só
  vale depois de marcar "Entendo os riscos" e confirmar: escrita nessas áreas permite alterar
  arquivos fora do fluxo de revisão da ISO 19650. Toda mudança fica na auditoria. Algumas células
  são fixas: o administrador sempre escreve em Gestão e Referência, a equipe sempre escreve no
  próprio WIP e quem não é leitor sempre lê as áreas da obra. A escrita concedida aparece na
  montagem própria da área (por exemplo `OBR1 – Gestão`).
- **Administrador só de uma obra:** o papel "Administrador do CDE" vale só na obra em que foi
  dado. Para alguém administrar só a obra `OBR1`, adicione a pessoa na aba **Membros** de `OBR1`
  com esse papel. Ser administrador do Nextcloud não dá papel em obra nenhuma.
- **Obra legada:** lista as regras da máscara. O administrador pode adicionar e remover regras.

A matriz é uma região com rolagem; ela recebe foco pelo teclado.

![Aba Permissões](../../test-reports/img/1.7-pt-permissoes.png)

O **simulador de acesso** responde "o que esta pessoa pode fazer neste caminho e por quê?".
Escolha um caminho dentro da obra e, se for administrador, uma pessoa. A tela mostra:

- a permissão efetiva que o Nextcloud dá àquele item;
- as participações e os grupos que explicam a permissão.

Para quem não é administrador, o simulador só mostra itens que a própria pessoa enxerga.

## Auditoria

A aba **Auditoria** é só para administradores. Os registros aparecem do mais recente para o mais
antigo, 50 por página.

A exportação em CSV traz todos os registros, em páginas de 200. O arquivo tem BOM (para abrir
acentos corretamente no Excel). Células que começam com `=`, `+`, `-` ou `@` são neutralizadas
para não executar fórmulas ao abrir o arquivo.

![Aba Auditoria](../../test-reports/img/1.7-pt-auditoria.png)

Uma obra vista por um participante comum (ele não é administrador) não mostra o formulário de
adicionar membro nem a aba Auditoria:

![Visão de um participante comum](../../test-reports/img/1.7-pt-ele1.png)

## Aba CDE no app Arquivos

No app Arquivos, selecione um arquivo, abra a barra lateral e escolha a aba **CDE**. Ela mostra
onde o arquivo está no CDE:

- **Obra:** nome da obra, com link para a página dela.
- **Área:** a área do CDE onde o arquivo está (por exemplo, Em andamento, Compartilhado,
  Publicado, Arquivado, Referência ou Gestão). Em obra legada, a área é Obra legada.
- **Equipe:** a equipe de tarefa, quando o arquivo está na pasta de uma equipe.
- **Seu papel:** o seu papel na obra.
- **Seu acesso:** se você pode só ler o arquivo ou também alterá-lo.

Um arquivo fora de obra (por exemplo, numa pasta pessoal) mostra **Fora de obra CDE**.

A aba só mostra o que você já enxerga. Se o arquivo está no WIP de outra equipe, a resposta é a
mesma de um arquivo que não existe, e a aba não revela o conteúdo. A aba só consulta o servidor
quando ela está aberta. Ela não altera nada: as permissões continuam como estão.

![Aba CDE no app Arquivos](../../test-reports/img/1.8-pt-sidebar.png)

## Lixeira da obra

A aba **Lixeira da obra**, na página da obra, mostra os itens excluídos do WIP. Ela existe só em obras ISO.

Quem vê o quê:

- **Administrador da obra:** todo o WIP.
- **Líder de equipe:** só o que está dentro da pasta WIP da própria equipe.
- **Outros papéis:** não veem a aba, e a API responde 403.

A lista é paginada e mostra o nome, a pasta, a data e quem excluiu o item.

### Restaurar um item

- Só itens da raiz da lixeira podem ser restaurados. Um arquivo dentro de uma pasta excluída não aparece separado: restaure a pasta inteira.
- Clique em **Restaurar**. A interface informa que o pedido foi aceito, mas a restauração acontece depois, pela fila do servidor. Ela não é imediata.
- A pasta pai é recriada dentro do WIP se tiver sumido.
- A restauração **nunca sobrescreve**. Se já existe um item com o mesmo nome, o restaurado volta como "nome (restored).ext" e os dois ficam na obra.
- Você recebe uma notificação (sino) quando a restauração termina, com sucesso ou com falha.
- Obra encerrada não permite restaurar.
- A aba não exclui nada definitivamente.

### Limitações

- A restauração depende do cron do servidor. Se o cron não rodar, o pedido fica na fila até que o administrador resolva.
- O item restaurado volta com a conta de serviço como autora da ação na Atividade do Nextcloud. Quem pediu a restauração aparece na auditoria da obra.
- Quem exclui um item no WIP também fica com uma cópia na própria lixeira pessoal, como em qualquer pasta do Nextcloud. Essa cópia continua mesmo depois que a pessoa sai da equipe.
- Mover um item do WIP para fora da obra (por exemplo, para a pasta pessoal) não passa pela lixeira: o item some da obra sem ficar lá para restauração.
- Não há limite para exclusão em massa de pastas nesta versão.
