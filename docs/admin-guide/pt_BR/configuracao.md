# Configuração

## Quem pode criar obras

Por padrão, só administradores do Nextcloud criam obras pela interface. Para liberar outras
pessoas, ponha-as num grupo do Nextcloud e registre o id do grupo na configuração
`project_creators` (lista JSON de ids de grupo):

```bash
occ config:app:set bimcde project_creators --type=array --value='["gestores-cde"]'
```

Para voltar ao padrão:

```bash
occ config:app:delete bimcde project_creators
```

Quem cria uma obra entra nela como **Administrador do CDE** e pode, a partir daí, adicionar
participantes e equipes. Pela linha de comando (`occ bimcde:project:create`) a restrição não se
aplica: quem tem acesso ao `occ` já administra o servidor.

> A mudança pode levar alguns segundos para valer em todos os processos do servidor web (cache
> local da configuração).
