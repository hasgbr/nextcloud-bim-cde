# Arquivo, retenção e encerramento da obra

**Arquivado** é o último estado de um contêiner: o arquivo fica guardado, somente leitura, junto com todo o seu histórico. Esta página é para o administrador da obra; líderes de equipe e a parte fornecedora líder só leem a tabela de retenção.

## Arquivar um contêiner (administrador)
1. Abra a obra e escolha **Arquivo**.
2. Em **Arquivar um contêiner**, clique em **Arquivar** no contêiner, informe um **motivo**, se quiser, e confirme.
3. O app confere os arquivos vigentes com as somas de verificação registradas na aprovação. Se algum não confere, nada é arquivado e a mensagem diz o contêiner.
4. O contêiner vai para a área de arquivo e não volta ao fluxo. O histórico continua visível na aba CDE do Files.

Um contêiner com pedido de revisão ou pacote de entrega em andamento não pode ser arquivado: decida-o antes.

## Prazo de retenção
Defina o **prazo de retenção** em anos (0 para nenhum) e clique em **Salvar**. A tabela lista cada contêiner arquivado com a data do arquivamento, o fim da retenção e a situação: *Dentro do prazo*, *Vence em breve* (90 dias) ou *Vencido*. O prazo é apenas informativo: o app avisa e **nunca apaga nada**.

![Aba Arquivar, com o prazo de retenção e a lista de contêineres arquivados](../../test-reports/img/5.6-pt-archive.png)

## Encerrar a obra (administrador)
Encerrar deixa todos os compartilhamentos **somente leitura para todos**, copia o trabalho em andamento para a área de arquivo e gera um **relatório final** (PDF) na pasta de gestão.

1. Em **Arquivo**, veja os avisos em **Encerrar a obra**. Pedidos de revisão e pacotes pendentes precisam ser decididos antes.
2. Clique em **Encerrar obra**, informe um motivo, se quiser, e confirme. Isso não pode ser desfeito pelo app.
3. Se alguma etapa não terminou, a obra continua encerrada e a página mostra um aviso; clique em **Concluir o encerramento** para completar o que falta.

![Obra encerrada: aviso na aba Arquivar](../../test-reports/img/5.6-pt-closed.png)

## Problemas
- *"A obra ainda não pode ser encerrada: …"* Decida os pedidos de revisão e os pacotes listados.
- *"O arquivo do contêiner … não confere com a soma de verificação registrada. Nada foi arquivado."* O arquivo foi alterado fora do aplicativo; restaure-o (versões ou backup) e avise o administrador.
- *"Não foi possível criar o relatório final."* Clique em **Concluir o encerramento** de novo.
