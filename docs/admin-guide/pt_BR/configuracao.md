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
