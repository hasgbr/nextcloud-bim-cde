# Enviar arquivos para revisão e aprovação

O arquivo em que você trabalha fica na pasta de **trabalho em andamento** da sua equipe. Ninguém de fora da equipe o vê. Para ficar disponível às outras equipes, ele passa pela revisão do líder da própria equipe; depois de aprovado, fica **Compartilhado** (código `C01` em português, `S01` em inglês).

## O que é preciso
- O arquivo está na pasta de trabalho em andamento da sua equipe (`<Obra> – Em andamento – <EQUIPE>`).
- O **nome** do arquivo segue a convenção da obra (veja *Nomes de arquivo e classificação*). Um nome errado impede o envio e a mensagem diz qual campo corrigir.
- A obra está ativa e usa a estrutura ISO.

## Enviar um arquivo (membros e líderes da equipe)
1. No Arquivos, abra o painel de **detalhes** do arquivo e escolha a aba **CDE**.
2. Em **Enviar para revisão**, escolha a **adequação** (por exemplo "Para coordenação") e, se quiser, um título.
3. Use **Enviar para revisão**. O conteúdo fica **congelado** nesse momento: se você continuar editando o arquivo na pasta de trabalho, a revisão continua olhando o que foi enviado.
4. Arquivos grandes são processados em segundo plano: o pedido mostra "Congelando o arquivo…" (ou "Compartilhando…" ao aprovar) e passa a "Aguardando a decisão" quando termina.

![Aba CDE do arquivo, com o envio para revisão](../../test-reports/img/5.3-en-sidebar-submit.png)

*Captura com a interface em inglês.*

## Decidir (líderes da equipe)
Abra a obra e escolha **Revisões**. A lista mostra os pedidos da sua equipe.
- **Baixe** o arquivo congelado e confira.
- **Aprovar**: o arquivo fica **Compartilhado** com o próximo código de revisão. A revisão compartilhada anterior, se houver, vai para a área de arquivados da obra antes de ser substituída. Você pode deixar um comentário.
- **Rejeitar**: o **motivo é obrigatório**; você pode listar as alterações pedidas. O autor é avisado e continua trabalhando na pasta de trabalho. Nada do que está compartilhado muda.
- Você não aprova o seu próprio envio, a menos que o administrador da obra ligue a opção *permitir autoaprovação* (cada uso fica na auditoria).
- O autor ou o líder da equipe pode **cancelar** um pedido que ainda aguarda decisão.

![Lista de revisões aguardando a decisão do líder da equipe](../../test-reports/img/5.3-en-reviews-pending.png)

*Captura com a interface em inglês.*

## Devolver um contêiner compartilhado ao trabalho (líderes da equipe)
Na lista **Contêineres** da mesma aba, use **Devolver ao trabalho em andamento**. A revisão compartilhada continua visível como histórico; o contêiner mostra a próxima revisão em andamento (por exemplo `C02.01`) até ser enviado de novo.

## Ver o histórico de um arquivo
Abra a aba **CDE** de um arquivo de contêiner no Files. Ela mostra o ID, o estado e a revisão, a adequação, a classificação e o título, e a **linha do tempo**: cada envio, aprovação, rejeição ou devolução, com quem fez, quando, o comentário, as alterações pedidas e o `sha256` abreviado com o tamanho. **Abrir esta revisão** abre a cópia daquela revisão (a compartilhada atual ou a arquivada), se você tem acesso. O histórico só é acrescentado, nunca editado. Os arquivos também recebem uma tag de sistema ("CDE: Compartilhado" etc.) que você pode usar na busca do Files; ela não pode ser atribuída à mão.

![Linha do tempo na aba CDE do arquivo](../../test-reports/img/5.4-en-sidebar-history.png)

*Captura com a interface em inglês.*

## Quem vê o quê
- Só a equipe dona (e, na lista de pedidos, o administrador da obra) vê os pedidos. O arquivo em revisão nunca é compartilhado: ele é lido pelo aplicativo.
- A lista **Contêineres** mostra o código da revisão no **seu** idioma (`C01` em português, `S01` em inglês): é a mesma revisão.

## Problemas
- *"Já existe um contêiner com este ID, de outra equipe."* O nome já é usado por outra equipe: escolha outro número.
- *"Este contêiner já está em revisão."* Já existe um pedido aberto para este nome: aguarde a decisão ou cancele-o.
- *"A aprovação não pôde ser concluída. Nada foi alterado; tente de novo ou veja a auditoria."* O pedido volta a "Aguardando a decisão"; tente de novo ou peça ao administrador para ver a auditoria.

## O checklist de revisão
Ao clicar em **Aprovar**, a janela mostra as **verificações automáticas** (nome do arquivo, metadados, tamanho e soma de verificação e, nos arquivos IFC, o esquema lido do cabeçalho) e os **critérios de revisão**, agrupados por categoria (CDE, conformidade, continuidade, comunicação, consistência e completude). Marque os critérios que você conferiu; os marcados como *obrigatório* precisam estar marcados para o botão funcionar. Se a obra só aceita alguns esquemas IFC e o arquivo usa outro, a janela explica e a aprovação fica bloqueada: rejeite o pedido e peça uma nova exportação. O administrador da obra escolhe os esquemas aceitos e os critérios na mesma aba.

![Janela de aprovação com as verificações automáticas e os critérios de revisão](../../test-reports/img/5.7-pt-approval-checklist.png)

![Aprovação bloqueada por uma verificação que falhou](../../test-reports/img/5.7-pt-approval-blocked.png)

![Configuração do checklist pelo administrador](../../test-reports/img/5.7-pt-checklist-settings.png)

