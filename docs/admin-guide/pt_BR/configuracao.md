# Configuração

## Quem pode criar obras

Por padrão, só administradores do Nextcloud criam obras pela interface. Para liberar outras
pessoas, ponha-as num grupo do Nextcloud e registre o id do grupo na configuração
`project_creators` (lista JSON de ids de grupo):

```bash
occ config:app:set bimcde project_creators --type=array --value='["gestores-cde"]'
```

Para conferir o valor gravado:

```bash
occ config:app:get bimcde project_creators
```

Com `--type=array`, o `--value` precisa ser JSON (colchetes e aspas), não uma lista separada por vírgulas.
Confira o id do grupo antes de gravar: é o nome que aparece na tela de grupos do Nextcloud.

Para voltar ao padrão:

```bash
occ config:app:delete bimcde project_creators
```

Pela interface, o mesmo ajuste está em **Administração › CDE BIM**, em "Quem pode criar obras".
Pelo terminal: `occ bimcde:setup --creators=gestores-cde`.

Quem cria uma obra entra nela como **Administrador do CDE** e pode, a partir daí, adicionar
participantes e equipes. Pela linha de comando (`occ bimcde:project:create`) a restrição não se
aplica: quem tem acesso ao `occ` já administra o servidor.

> A mudança pode levar alguns segundos para valer em todos os processos do servidor web (cache
> local da configuração).

## Criação automática da conta de serviço

Ao ativar o app, se a conta de serviço (`service_account`, padrão `cde`) **não existir**, o CDE BIM a cria e a protege (ver a [instalação](instalacao.md), seção 4). Uma conta que já existe nunca é alterada sozinha. Para desligar a criação automática (por exemplo, quando outro processo cria a conta):

```bash
occ config:app:set bimcde auto_provision --value=0
```

Para voltar ao padrão: `occ config:app:delete bimcde auto_provision`.

## Cache de fragments do visualizador

O visualizador converte cada IFC no navegador na primeira abertura e guarda o resultado (os
"fragments") no servidor, na pasta de dados do app, para que as próximas aberturas pulem a
conversão. Quem pode alterar o arquivo (a equipe dona) ou é Administrador/Parte fornecedora líder da
obra alimenta o cache compartilhado; os demais usuários guardam só o próprio. A entrada é invalidada
sozinha quando o arquivo muda, e um trabalho semanal apaga o que ficou sem arquivo de origem.

O tamanho máximo de cada entrada (em MB, padrão 512) é configurável:

```bash
occ config:app:set bimcde fragments_max_mb --type=integer --value=1024
```

O espaço que cada usuário pode ocupar com o próprio cache (os que não alimentam o compartilhado) tem
cota própria, em MB (padrão 2048): `occ config:app:set bimcde fragments_user_max_mb --type=integer --value=1024`.
O cache compartilhado tem um teto global próprio, em MB (padrão 4096):
`occ config:app:set bimcde fragments_shared_max_mb --type=integer --value=8192`. Acima dele, novas
gravações no cache compartilhado são recusadas (413) até o trabalho semanal liberar espaço. Só
arquivos dentro de uma obra alimentam o cache compartilhado; um arquivo da pasta pessoal de alguém
fica sempre no cache só dessa pessoa.
Cada gravação no cache compartilhado aparece na auditoria da obra como `fragments.shared_stored`. O
espaço do cache não conta na cota de ninguém; limite o corpo das requisições no servidor web
(`LimitRequestBody` no Apache, `client_max_body_size` no nginx) em torno de `fragments_max_mb`.

Um fragment costuma ocupar entre 15% e 40% do tamanho do IFC. Para esvaziar o cache de uma vez, apague a pasta `fragments` dentro de `appdata_*/bimcde` (na pasta
de dados) e rode `occ files:scan-app-data bimcde`; o visualizador volta a converter e a guardar.

## Lembretes de prazo

Um job que roda a cada 6 horas (`DueDatesJob`) avisa o responsável de um apontamento quando o prazo está entre 1 e 3 dias, é hoje ou
passou há até 7 dias (um aviso de cada tipo por prazo; mudar o prazo ou reatribuir rearma o aviso). Apontamentos fechados ou resolvidos, sem
responsável, e obras encerradas ficam de fora. Precisa do cron do sistema (veja *Instalação*). Para rodar à mão:
`occ background-job:list | grep DueDatesJob` e `occ background-job:execute <id> --force-execute`; rodar de novo no mesmo
dia não envia nada novo. Os avisos chegam ao sino, ao fluxo de Atividades e ao resumo por e-mail, a menos que o usuário
o tenha desligado em *Configurações pessoais › Notificações*.

## Fluxo de revisão (enviar para revisão e aprovar)

Os arquivos enviados para revisão ficam congelados na pasta `_STAGING` da obra e, depois de aprovados, são copiados para a área compartilhada.
Arquivos maiores que `review_async_bytes` (padrão 52 428 800 bytes = 50 MiB) são processados por um job em segundo plano, então o **cron do
sistema é obrigatório** (a cada 5 minutos). Mude o limite com `occ config:app:set bimcde review_async_bytes --value=<bytes>`.

Se um processo morre no meio de uma cópia, o `ReviewRecoveryJob` (a cada 10 minutos) retoma o pedido quando ele não avançou por
`review_stuck_minutes` minutos (padrão 30, mínimo 5): `occ config:app:set bimcde review_stuck_minutes --value=45`. Defina um valor acima da cópia mais longa
esperada. Um pedido parado em "Compartilhando…" ou "Congelando o arquivo…" por muito tempo, com um erro na auditoria da obra
(`review.failed`), precisa da atenção do administrador.

Os pacotes de entrega (autorização pela parte fornecedora líder, aceitação pela parte requerente) usam as mesmas configurações: aceitar um pacote
com mais de 5 contêineres, ou cujos arquivos somam mais que `review_async_bytes`, é publicado por um job em segundo plano (`PackageJob`), e um
pacote parado em "Sendo publicado" é retomado pelo `ReviewRecoveryJob` depois de `review_stuck_minutes`. Um pacote que continua nesse estado com
erro exige a atenção do administrador (auditoria: `package.integrity_mismatch` indica que um arquivo compartilhado foi alterado fora do
aplicativo). Ver `docs/packages.md`.

O administrador da obra pode permitir que o autor aprove o próprio envio (desligado por padrão; todo uso fica na auditoria) na aba
**Revisões** da obra. Veja `docs/workflow.md` para o desenho e o comportamento em falhas.

## Arquivo, retenção e encerramento da obra

Só o administrador da obra arquiva contêineres e encerra a obra (aba **Arquivo**). O prazo de retenção (0–100 anos, 0 = nenhum) também é definido ali; ele é **informativo**: o aplicativo avisa sobre os contêineres arquivados vencidos ou que vencem em até 90 dias e **nunca apaga** nada. Encerrar a obra deixa todos os compartilhamentos somente leitura para todos (inclusive administradores), copia o trabalho em andamento para `03_ARQUIVADO/_WIP/<EQUIPE>/` (até 20 000 arquivos por equipe; isso duplica o espaço em disco deles) e gera `<CÓDIGO>-final-report.pdf` na pasta de gestão. Se uma etapa falha, a obra continua encerrada e a página pede para concluir o encerramento; o `occ bimcde:repair` mantém os compartilhamentos somente leitura. Reabrir uma obra encerrada não existe no aplicativo. Veja `docs/archive.md`.

## Checklist de revisão

Na aba **Revisões** de uma obra, o administrador escolhe os **esquemas IFC** que a obra aceita (`IFC2X3`, `IFC4`, `IFC4X3`; nenhum marcado significa qualquer um) e os critérios de revisão (os seis padrão, um por categoria da ISO 19650-4, podem ser desligados ou tornados obrigatórios; dá para acrescentar até 20 critérios próprios). A verificação do esquema lê o cabeçalho do arquivo IFC congelado e só bloqueia a aprovação quando a obra restringe os esquemas; vale a regra em vigor na hora da aprovação, mesmo que ela tenha mudado depois do envio. As alterações são auditadas (`review.checklist_changed`). O resultado de cada aprovação (verificações automáticas e critérios que o líder confirmou) fica no histórico imutável do contêiner. Veja `docs/workflow.md`.

## Plano de entregas (TIDP/MIDP)

A aba **Entregas** (obras ISO) guarda o plano de entregas da obra: até 5000 itens, cada um com o ID previsto do contêiner (validado pela convenção de nomenclatura), equipe, marco, data prevista, responsável e estado-alvo (compartilhado ou publicado). Administrador e parte fornecedora líder editam qualquer equipe; o líder de equipe edita a sua; a parte requerente e os membros leem. A situação (entregue, atrasado, pendente) é calculada a partir do fluxo: nenhum usuário marca "entregue". A exportação e a importação usam CSV e XLSX com leitor e escritor próprios do app (sem biblioteca de planilhas; ver o ADR-006): a importação tem limites de 4 MB, 5000 linhas e 40 colunas, recusa XML com `DOCTYPE`, é limitada a 30 por hora por usuário, simula antes de aplicar e é tudo ou nada. As ações ficam na auditoria (`deliverable.*`). O alerta de prazo D-3 e o widget do Dashboard ainda não usam o plano. Veja `docs/deliverables.md`. A migration `Version000505Date20261219000000` cria a tabela `bimcde_deliverables`.

## Troca de metadados (CSV/XLSX)

A aba **Metadados** (obras ISO) exporta o registro de documentos (ID, título, descrição, equipe, estado, revisão, adequação, classificação, datas, tamanho, SHA-256 e caminho) em CSV ou XLSX para todos os membros do fluxo, filtrado como a lista de contêineres (o leitor só vê o que está publicado). Os nomes de estado e os códigos de revisão usam o idioma dos **documentos da obra** (`document_language` nas configurações da obra, ou o idioma do modelo), e não o do usuário. Só o administrador importa, e só com a obra ativa: a importação atualiza título, descrição, código de adequação e classificação de contêineres existentes (identificados pelo ID; colunas ausentes não são tocadas, célula vazia limpa o campo), simula antes de aplicar e é tudo ou nada. Nunca cria contêineres nem muda estado, revisão ou arquivos. Limites: 4 MB, 5000 linhas, 40 colunas, 30 importações e 60 exportações por hora por usuário. As ações ficam na auditoria (`metadata.exported`, `metadata.imported`). Não há tabela nem migration nova. Veja `docs/metadata-exchange.md`.

## Integridade da trilha de auditoria e auditoria de leituras
Cada registro de auditoria é selado com um HMAC-SHA256 encadeado por obra (chave derivada do `secret` do Nextcloud; por isso **proteja o `config.php` e não troque o segredo sem reselar**). Confira com `occ bimcde:audit:verify` (por exemplo, num cron semanal; código de saída `1` em caso de problema) e guarde uma exportação assinada fora do servidor (`occ bimcde:audit:export`), a única forma de provar que registros foram apagados do fim de uma trilha. Os registros anteriores à atualização para esta versão foram selados no momento da atualização. Em obras sensíveis, `occ bimcde:project:sensitive <CÓDIGO> --audit-reads` registra as leituras de arquivos (custo: uma consulta a cada leitura de arquivo no servidor enquanto houver ao menos uma obra auditada). Ver `docs/audit-chain.md` e a entrada "A verificação da auditoria falha" do runbook.

## Verificação de integridade dos arquivos
Um job diário (`IntegrityJob`, exige o cron do sistema) compara a cópia compartilhada e a publicada vigentes de cada contêiner com o SHA-256 e o tamanho registrados na aprovação ou aceitação, e procura arquivos órfãos nas áreas controladas. Ele lê o conteúdo do que mudou desde a última execução mais uma amostra diária de 10%; existência e tamanho são conferidos em todos. Arquivos alterados há menos de 30 minutos ficam para a próxima execução, para não acusar uma aprovação em andamento. Quando acha algo novo, os administradores da obra recebem uma notificação no sino, a trilha de auditoria registra `integrity.failed` e a aba CDE do contêiner mostra um aviso; a aba Auditoria mostra os detalhes. Rode manualmente com `occ bimcde:integrity:verify [<CÓDIGO>] [--full]` (código de saída `1` se houver problema) e confira o resto (pastas, grupos, shares, membros, arquivos, só leitura) com `occ bimcde:consistency:check`. Nada é consertado automaticamente. Ver [`../../integrity.md`](../../integrity.md) e a entrada "A verificação de integridade dos arquivos falha" do runbook.
