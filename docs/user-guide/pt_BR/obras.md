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
  de equipe, a equipe.
- **Encerrar:** pede um motivo obrigatório (por exemplo, "fim do contrato"). A participação não é
  apagada; fica no histórico.

![Aba Membros](../../test-reports/img/1.7-pt-membros.png)

## Permissões e simulador

A aba **Permissões** depende do tipo da obra:

- **Obra ISO:** matriz de papel × área. Cada célula mostra o que o papel pode fazer naquela área,
  conforme os compartilhamentos do próprio app.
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
