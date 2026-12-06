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

Quem cria uma obra entra nela como **Administrador do CDE** e pode, a partir daí, adicionar
participantes e equipes. Pela linha de comando (`occ bimcde:project:create`) a restrição não se
aplica: quem tem acesso ao `occ` já administra o servidor.

> A mudança pode levar alguns segundos para valer em todos os processos do servidor web (cache
> local da configuração).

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
