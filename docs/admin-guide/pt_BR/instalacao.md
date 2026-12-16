# Instalação

Este guia instala o CDE BIM (`bimcde`) a partir do **pacote pronto** de cada release. Não é preciso compilar nada no servidor.

## 1. Requisitos

| Item | Requisito |
|---|---|
| Nextcloud | **35** (o app declara `min-version` e `max-version` 35) |
| PHP | 8.3 a 8.5 |
| Banco de dados | o que o seu Nextcloud já usa (testado com PostgreSQL 16) |
| Apps nativos ativos | Arquivos, Compartilhamento (`files_sharing`), Versões (`files_versions`) e Lixeira (`files_trashbin`) |
| Tarefas em segundo plano | **cron do sistema** a cada 5 minutos (modo "Cron" em Configurações de administração › Configurações básicas) |
| Armazenamento | os arquivos de todas as obras ficam na conta de serviço; planeje o espaço (cada revisão vira uma cópia) |

Antes de instalar em produção, faça o **backup** de banco, dados e `config.php`, juntos (ver [conta dona](conta-dona.md), seção 7.4).

## 2. Baixar o pacote

1. Abra a página de releases do projeto: <https://github.com/hasgbr/nextcloud-bim-cde/releases>.
2. Em **Assets** da versão desejada, baixe dois arquivos:
   - `bimcde-<versão>.tar.gz` (o pacote);
   - `bimcde-<versão>.tar.gz.sha256` (a soma de verificação).
3. Confira a integridade, na pasta em que baixou:

```bash
sha256sum -c bimcde-<versão>.tar.gz.sha256
```

A saída deve ser `bimcde-<versão>.tar.gz: OK`. Se não for, baixe de novo e não instale.

## 3. Instalar no servidor

Os exemplos supõem o Nextcloud em `/var/www/nextcloud` e o servidor web rodando como `www-data`. Ajuste os caminhos e o usuário ao seu ambiente.

1. Descubra a pasta de apps de terceiros. Normalmente é `custom_apps` (a chave `apps_paths` do `config.php` precisa ter uma pasta gravável):

```bash
sudo -u www-data php /var/www/nextcloud/occ config:system:get apps_paths
```

2. Extraia o pacote nessa pasta. O arquivo já contém a pasta `bimcde/`:

```bash
sudo tar -xzf bimcde-<versão>.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/bimcde
```

3. Ative o app:

```bash
sudo -u www-data php /var/www/nextcloud/occ app:enable bimcde
```

Pela interface web, também é possível ver o app em **Aplicativos › Seus aplicativos**, depois de extrair o pacote.

## 4. Configuração inicial (uma vez)

Não é preciso criar contas nem ajustar a configuração à mão. Ao **ativar o app**, o CDE BIM cria a **conta de serviço** (`cde`) com uma senha aleatória que é descartada, bloqueia o login dela e a protege contra exclusão. O resto se faz em **Administração › CDE BIM**:

> **O que acontece se você não fizer isso?** O app já funciona depois de ativado: a conta de serviço existe e os administradores do Nextcloud criam obras. Mas só os administradores criam obras até você escolher grupos, e a lixeira e as versões ficam com a retenção padrão do Nextcloud, que pode apagar arquivos das obras quando falta espaço. Por isso o CDE BIM avisa o administrador: uma faixa amarela na página **CDE BIM** e os avisos em **Administração › Visão geral**, ambos com o caminho para esta tela, até tudo ficar em ordem.

1. Abra **Administração › CDE BIM** (como administrador do Nextcloud). A página mostra três itens e o estado de cada um:
   - **Conta de serviço:** deve aparecer como protegida. Se ainda não existe (por exemplo, a criação automática foi desligada), use **Criar e proteger a conta de serviço**. Se a conta já existia, o app **não a altera** (pode ser de uma pessoa). Na primeira ativação, sem uid escolhido pelo administrador, ele cria e passa a usar outra conta (`cde-bim`, ou `cde-bim-2`… se estiver ocupada) e a tela mostra isso, com a opção **Usar "cde" no lugar** se a conta existente for mesmo a de serviço (por exemplo, preparada antes com arquivos). Fora desse caso, confirme que ela é a conta de serviço e use **Proteger a conta**, ou **Criar outra conta de serviço** se ela for de uma pessoa. A troca só é possível enquanto nenhuma obra tiver sido criada.
   - **Quem pode criar obras:** os administradores do Nextcloud sempre podem; escolha grupos (por exemplo, `gestores-cde`) para permitir a mais pessoas e use **Salvar**.
   - Ao usar qualquer botão que **altera** a configuração, o Nextcloud pede a **senha do administrador** (confirmação de senha), como em outras telas sensíveis.
   - **Retenção da lixeira e das versões:** use **Definir a retenção recomendada (90, 365)** para o Nextcloud não apagar itens de qualquer idade. O botão fica desabilitado se o `config.php` for somente leitura; nesse caso defina os valores no arquivo.
2. Abra **Administração › Visão geral** e confira os avisos do CDE BIM (conta de serviço, retenção, backup). O backup continua sendo uma etapa **manual**: veja [conta dona](conta-dona.md), seção 7.4.
3. Entre com um administrador ou com um usuário dos grupos escolhidos, abra **CDE BIM** no menu de apps e crie a primeira obra.

### Pelo terminal

O mesmo caminho existe como um comando, útil em instalações automatizadas. Pode ser repetido sem prejuízo:

```bash
sudo -u www-data php /var/www/nextcloud/occ bimcde:setup --creators=gestores-cde --retention
```

Sem opções, o comando só mostra a situação e cria a conta de serviço se ela não existir. `--creators` define os grupos, `--retention` ajusta a retenção insegura e `--adopt-account` protege uma conta de serviço que já existe (remove a senha dela e bloqueia o login); `--alternative-account` e `--use-existing-account` fazem a troca descrita acima. Veja [`occ.md`](occ.md).

### Desligar a criação automática

Se a conta de serviço deve ser criada por outro meio (por exemplo, um backend de usuários próprio), desligue antes de ativar o app:

```bash
sudo -u www-data php /var/www/nextcloud/occ config:app:set bimcde auto_provision --value=0
```

### Alternativa manual

Os passos antigos continuam válidos: `occ user:add --display-name "Conta de serviço CDE" cde`, depois `occ bimcde:service-account:harden`, `occ config:app:set bimcde project_creators --type=array --value='["gestores-cde"]'` e `occ config:system:set trashbin_retention_obligation --value="90, 365"` (o mesmo para `versions_retention_obligation`).

## 5. Atualizar

1. Faça o backup (banco, dados e `config.php` juntos).
2. Baixe e confira o pacote da nova versão (seção 2).
3. Substitua a pasta do app e deixe o Nextcloud rodar as migrações:

```bash
sudo -u www-data php /var/www/nextcloud/occ maintenance:mode --on
sudo rm -rf /var/www/nextcloud/custom_apps/bimcde
sudo tar -xzf bimcde-<versão>.tar.gz -C /var/www/nextcloud/custom_apps/
sudo chown -R www-data:www-data /var/www/nextcloud/custom_apps/bimcde
sudo -u www-data php /var/www/nextcloud/occ upgrade
sudo -u www-data php /var/www/nextcloud/occ maintenance:mode --off
```

4. Se o servidor usa cache de rotas em memória (APCu), reinicie o servidor web (por exemplo `sudo systemctl restart apache2`) para que as rotas novas passem a valer.

Ao **atualizar o Nextcloud** para uma versão maior, atualize o app **antes**: sem versão compatível, o Nextcloud desativa o app, e as obras em modo legado perdem a máscara de permissões (ver ADR-001).

## 6. Desinstalar

`occ app:disable bimcde` desativa o app sem apagar nada: os arquivos continuam na conta de serviço, como pastas e compartilhamentos comuns do Nextcloud. **Nunca exclua nem desative a conta de serviço.**

Remover o app (`occ app:remove bimcde`) também **não apaga dados**, de propósito: as obras, as revisões e a trilha de auditoria são o registro de conformidade da empresa. O que continua no servidor:

- as tabelas `oc_bimcde_*` do banco (24 tabelas: obras, equipes, participações, contêineres, revisões, apontamentos, auditoria, entre outras);
- as pastas das obras e os compartilhamentos, na conta de serviço (padrão `cde`), e os grupos `bimcde-*` criados pelo app;
- as etiquetas de sistema do estado do contêiner (uma por estado) e as chaves de configuração do app (`oc_appconfig`, `appid = 'bimcde'`).

Sem o app, as permissões dos compartilhamentos nativos continuam valendo (a máscara de permissões das obras em modo legado não, ver ADR-001). Para apagar tudo, faça **antes** um backup do banco e dos arquivos e peça a quem administra o banco para remover esses itens; o Nextcloud não remove tabelas de apps sozinho.

## 7. Problemas comuns

| Sintoma | Causa provável |
|---|---|
| `app:enable` diz que o app não é compatível | O Nextcloud não é da versão 35, ou o PHP está fora de 8.3–8.5 |
| O app não aparece | A pasta não é `bimcde` (o nome da pasta precisa ser igual ao ID do app), ou o dono dos arquivos não é o usuário do servidor web |
| Página do app em branco ou 404 depois de atualizar | Cache de rotas: reinicie o servidor web |
| Restauração da lixeira da obra não acontece, ou os lembretes de prazo não chegam | O cron do sistema não está rodando |
