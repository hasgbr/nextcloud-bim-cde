# Roteiro de demonstração ponta a ponta (v0.5-beta)

Percorre o fluxo completo do CDE numa instância de desenvolvimento, com as contas fictícias do seed (`dev/seed.sh`). Serve como roteiro de aceite da fase 5 e como apresentação do produto. Tempo estimado: 30 a 40 minutos.

- **Pré-requisitos:** instância de dev no ar (`dev/start.sh`), seed aplicado, app habilitado e migrations em dia (`dev/occ migrations:migrate bimcde`), `npm run build` feito. O cron deve estar rodando (jobs de arquivos grandes e de integridade).
- **Contas** (senha em `/root/.nc-dev-credentials`, só na instância de dev): `gestor1` (administrador), `coord1` (parte fornecedora líder), `contratante1` (parte requerente), `arq_lider` e `arq1` (equipe ARQ), `ele1` (equipe ELE), `leitor1` (leitor).
- **Dados:** a obra é fictícia (`DEMO1`). Use os IFC e o PDF pequenos de `tests/fixtures/`. Nada de dados reais.
- **Idiomas:** repita os passos 5 e 7 com um usuário em inglês para ver `S01`/`P01` no lugar de `C01`/`P01` (a letra do estado segue o idioma de quem vê, ISO-10/11).

## 1. Criar a obra e as equipes (ISO-04, ISO-05)
1. Como `gestor1`, abra **CDE BIM** › **Nova obra**: código `DEMO1`, nome "Obra Exemplo", template ISO pt_BR, equipes ARQ, EST, ELE e HID.
2. Em **Membros**, adicione `arq_lider` (líder da equipe ARQ), `arq1` (membro da ARQ), `ele1` (membro da ELE), `coord1` (parte fornecedora líder), `contratante1` (parte requerente) e `leitor1` (leitor).
3. **Verifique:** em **Permissões**, o simulador mostra que `ele1` vê a obra toda e edita só o WIP da ELE; `leitor1` vê só a área de publicados. No Arquivos, `ele1` não vê o WIP da ARQ.

## 2. Convenção de nomes e classificação (ISO-01)
1. Em **Nomes de arquivo**, confira o padrão `Obra-Originador-Volume-Nível-Tipo-Disciplina-Número` e, se quiser, importe uma tabela de classificação em CSV fictícia.
2. Tente enviar um arquivo com nome fora do padrão: o envio é recusado e a mensagem diz qual campo corrigir.

## 3. Trabalho em andamento e envio para revisão (ISO-03, ISO-07)
1. Como `arq1`, coloque `DEMO1-ARQ-ZZ-ZZ-M3-A-0001.ifc` na pasta `DEMO1 – Em andamento – ARQ`.
2. No painel de detalhes do arquivo, aba **CDE** › **Enviar para revisão** (adequação "Para coordenação"). O conteúdo é congelado: edite o arquivo depois e veja que a revisão continua com o que foi enviado.
3. **Verifique:** o checklist automático (nome, esquema IFC, tamanho e checksum) aparece no pedido.

## 4. Aprovação para compartilhamento: revisão C01 (decisão A)
1. Como `arq_lider`, abra **Revisões**, baixe o arquivo congelado, confirme os critérios obrigatórios e **Aprovar**.
2. **Verifique:** o arquivo está em `Obra/01_COMPARTILHADO/ARQ/`, somente leitura para todos (tente salvar por WebDAV como `arq1`: 403); a aba CDE mostra `C01 — Compartilhado`, o aprovador, a data e o checksum.
3. Ensaio da rejeição: envie outro arquivo, rejeite com motivo e veja que nada compartilhado muda.

## 5. Apontamento sobre o modelo (fase 3)
1. Como `ele1`, abra o IFC no visualizador (**Abrir no visualizador BIM**), selecione um elemento, crie um apontamento e atribua a `arq1`.
2. **Verifique:** `arq1` recebe a notificação no sino, no idioma dele. Exporte um `.bcfzip` da lista de apontamentos.

## 6. Nova versão: revisão C02
1. `arq1` altera o arquivo no WIP e envia de novo; `arq_lider` aprova.
2. **Verifique:** a revisão C01 foi para `Obra/03_ARQUIVADO/ARQ/<ID>/C01/` antes de ser substituída, e a linha do tempo mostra C01 e C02 com o checksum de cada uma.

## 7. Pacote de entrega: autorização e aceitação (ISO-08, decisão B)
1. Como `coord1`, abra **Pacotes** › **Novo pacote**, marque o contêiner, **Enviar para autorização**, depois **Autorizar**. Baixe o relatório em PDF (lista de itens, revisões, checksums e decisões).
2. Como `contratante1`, **Aceitar e publicar**.
3. **Verifique:** o arquivo está em `Obra/02_PUBLICADO/ARQ/` como `P01`; `leitor1` o vê em `DEMO1 – Publicado`; o PDF do relatório traz todos os IDs.

## 8. Plano de entregas e metadados (ISO-14, ISO-15)
1. Em **Entregas**, importe um CSV fictício com o plano (TIDP/MIDP): o item previsto passa a "entregue" quando o contêiner é aprovado.
2. Em **Metadados**, exporte o registro de documentos, edite o título de uma linha, importe em simulação (mostra a diferença) e depois aplique.

## 9. Auditoria e integridade (ISO-16)
1. Em **Auditoria**, confira a cadeia (**Verificar**) e baixe a trilha assinada.
2. Terminal: `sudo -n dev/occ bimcde:audit:verify DEMO1` e `sudo -n dev/occ bimcde:integrity:verify DEMO1 --full --grace 0` (ambos devem terminar com sucesso).
3. Adultere de propósito uma cópia publicada na instância de dev (como `cde`, pela API de arquivos do Nextcloud) e repita `bimcde:integrity:verify`: o problema `checksum` é acusado, `gestor1` recebe o aviso no sino e a aba **Auditoria** mostra o cartão de integridade. Restaure o conteúdo e rode de novo: `integrity.recovered`.

## 10. Arquivamento e encerramento
1. Em **Arquivo**, defina o prazo de retenção, arquive um contêiner e veja que ele sai do fluxo mantendo o histórico.
2. **Encerrar obra**: todos os compartilhamentos viram somente leitura para todos; o relatório final (PDF) aparece na pasta de gestão. Tente gravar por WebDAV como qualquer membro: 403.

## Resultado esperado
Todas as verificações acima passam, nenhum arquivo é movido ou apagado fora das cópias verificadas por checksum, e cada decisão tem ator, data e registro na trilha encadeada. As mesmas verificações estão automatizadas em `tests/Server/` e `tests/e2e/` (ver `docs/test-reports/fase-5.md`).
