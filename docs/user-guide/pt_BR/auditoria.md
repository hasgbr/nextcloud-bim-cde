# Trilha de auditoria e relatório de participação

A aba **Auditoria** (só o administrador da obra) lista tudo o que aconteceu na obra: quem fez o quê e quando. Cada registro tem um selo que o liga ao anterior; assim, um registro alterado, movido ou apagado depois pode ser detectado.

## Conferir a integridade
Clique em **Verificar integridade**. Uma mensagem verde diz quantos registros foram conferidos e que a cadeia está íntegra. Uma mensagem vermelha lista os registros que falham, com o motivo (alterado, falta um antes deste, movido e assim por diante). Se a conferência falhar, não edite nada e chame o administrador do sistema: o runbook explica o que fazer.

## Exportar a trilha assinada
**Exportar trilha assinada** baixa um arquivo JSON com todos os registros e seus selos. **Guarde uma cópia fora do servidor** (por exemplo, ao fim de cada fase): é a única forma de provar depois que registros foram apagados do fim da trilha. O administrador do sistema pode conferir o arquivo com o banco. O servidor recusa exportar uma trilha que já falha na conferência. **Exportar CSV** dá uma planilha simples, sem selos, para leitura.

## Relatório de participação
Na aba **Membros**, **Relatório de participação** baixa um CSV com o que a pessoa fez na obra, o que leu (quando a auditoria de leituras estava ligada), o que foi registrado sobre a participação dela e os últimos registros com seus selos. Use ao encerrar uma participação. Cada relatório gerado também fica registrado na trilha.

## Auditoria de leituras
Numa obra sensível, o administrador do sistema pode também registrar quem abriu cada arquivo. Com ela ligada, o relatório mostra essas leituras. Abrir o mesmo arquivo de novo em até dez minutos conta uma vez.

## Integridade dos arquivos
Abaixo da trilha, o cartão **Integridade dos arquivos** mostra o resultado da última verificação dos arquivos das áreas controladas (cópias compartilhada e publicada): eles são comparados com o checksum e o tamanho registrados na aprovação ou aceitação. A verificação roda todo dia no servidor; o cartão diz quando foi a última. Se achar um arquivo alterado, removido ou que ninguém registrou, o cartão lista os problemas, os administradores da obra recebem uma notificação e a aba CDE do contêiner mostra um aviso. Não corrija o arquivo por conta própria: chame o administrador do sistema, que tem um procedimento no runbook.
