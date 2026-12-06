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

1. **Crie a conta de serviço** que guardará os arquivos das obras (padrão `cde`). Escolha uma senha longa; ela será trocada no passo seguinte:

```bash
sudo -u www-data php /var/www/nextcloud/occ user:add --display-name "Conta de serviço CDE" cde
```

2. **Proteja a conta** (senha aleatória descartada, login bloqueado, proteção contra exclusão):

```bash
sudo -u www-data php /var/www/nextcloud/occ bimcde:service-account:harden
```

3. **Defina quem pode criar obras** (grupos de gestores; ver [Configuração](configuracao.md)):

```bash
sudo -u www-data php /var/www/nextcloud/occ config:app:set bimcde project_creators --type=array --value='["gestores-cde"]'
```

4. **Ajuste a retenção** da lixeira e das versões, para o Nextcloud não apagar itens de qualquer idade:

```bash
sudo -u www-data php /var/www/nextcloud/occ config:system:set trashbin_retention_obligation --value="90, 365"
sudo -u www-data php /var/www/nextcloud/occ config:system:set versions_retention_obligation --value="90, 365"
```

5. Abra **Administração › Visão geral** e confira os avisos do CDE BIM (conta de serviço, retenção, backup).
6. Entre com um usuário do grupo de gestores, abra **CDE BIM** no menu de apps e crie a primeira obra.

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

## 7. Problemas comuns

| Sintoma | Causa provável |
|---|---|
| `app:enable` diz que o app não é compatível | O Nextcloud não é da versão 35, ou o PHP está fora de 8.3–8.5 |
| O app não aparece | A pasta não é `bimcde` (o nome da pasta precisa ser igual ao ID do app), ou o dono dos arquivos não é o usuário do servidor web |
| Página do app em branco ou 404 depois de atualizar | Cache de rotas: reinicie o servidor web |
| Restauração da lixeira da obra não acontece, ou os lembretes de prazo não chegam | O cron do sistema não está rodando |
