# Pacotes de entrega: autorizar e aceitar

Quando um contêiner está **Compartilhado**, ele pode ser entregue. A entrega é decidida sobre o **pacote inteiro**, não item a item: a **parte fornecedora líder** autoriza e a **parte requerente** aceita. Aceitar publica todos os itens (código `P01` e seguintes); rejeitar devolve o pacote e nada é publicado.

## O que é preciso
- Os contêineres estão **Compartilhados** (aprovados em *Revisões*) e não estão em outro pacote que ainda aguarda decisão.
- A obra está ativa e usa a estrutura ISO.
- Montar pacotes: administrador da obra, parte fornecedora líder ou líder de equipe (este só com os contêineres da equipe que lidera).

## Montar e enviar (administrador, parte fornecedora líder, líder de equipe)
1. Abra a obra e escolha **Pacotes**, depois **Novo pacote**.
2. Informe um **título**, se quiser um **marco**, e marque os contêineres. O rascunho pode ser editado ou excluído até ser enviado.
3. Use **Enviar para autorização**. O app confere cada arquivo contra o registro da sua aprovação e **congela** a revisão, o tamanho e o checksum de cada item. Se um arquivo não confere, nada é enviado e a mensagem diz qual contêiner.
4. Os contêineres do pacote ficam reservados: não podem ser aprovados de novo nem devolvidos ao trabalho em andamento até o pacote ser decidido.

## Autorizar (parte fornecedora líder)
Em **Pacotes**, use **Autorizar** (comentário opcional) ou **Rejeitar** (**motivo obrigatório**). A decisão vale para o pacote inteiro.

## Aceitar (parte requerente)
Use **Aceitar e publicar** ou **Rejeitar** (**motivo obrigatório**). Aceitar copia cada arquivo para a área de publicados como a próxima revisão publicada, depois de arquivar a publicada anterior. Pacotes grandes são publicados em segundo plano: o cartão mostra "Sendo publicado" e se atualiza ao terminar.

## O relatório
**Baixar relatório (PDF)** fica disponível assim que o pacote é enviado. Ele lista cada contêiner com as revisões compartilhada e publicada e o `sha256`, e as decisões com quem e quando. O relatório sai no **idioma dos documentos da obra**, então é igual para quem o baixar.

## Depois de uma rejeição
Nada do que está compartilhado muda. Os contêineres ficam livres de novo: corrija o que foi pedido na pasta de trabalho em andamento, envie para revisão como de costume e monte um novo pacote.

## Quem vê o quê
O administrador e a parte fornecedora líder veem todos os pacotes; a parte requerente vê os que chegaram à sua decisão; as equipes veem os pacotes que incluem seus contêineres. Leitores não veem esta aba. A linha do tempo (aba CDE no Files) mostra *Autorizado*, *Rejeitado* e *Aceito* com o código da revisão no **seu** idioma e abre a cópia publicada vigente ou a arquivada.

## Problemas
- *"O contêiner … já está em outro pacote de entrega que ainda não foi decidido."* Aguarde a decisão ou rejeite esse pacote antes.
- *"O arquivo compartilhado do contêiner … não confere com o checksum registrado. Nada foi enviado."* O arquivo foi alterado fora do aplicativo; restaure-o (versões ou backup) e avise o administrador.
- *"A publicação ainda não pôde ser concluída. O sistema tentará de novo…"* O pacote continua em "Sendo publicado" e é retomado sozinho; se persistir, peça ao administrador que consulte a auditoria.
