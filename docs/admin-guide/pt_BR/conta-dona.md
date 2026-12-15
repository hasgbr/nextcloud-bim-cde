# Conta dona das obras

> **ATENÇÃO:**
> - **Nunca exclua, desative nem transfira a conta de serviço** (padrão `cde`). Ela é dona dos arquivos de **todas** as obras: excluí-la apaga os arquivos; desativá-la esconde as obras dos membros.
> - **Com o app `bimcde` desativado, a conta NÃO está protegida.** A trava contra exclusão é parte do app; o Nextcloud não oferece meio de proteger uma conta quando o app está desligado. Nesse intervalo (por exemplo, depois de um travamento, ou quando uma atualização do Nextcloud desativa o app), **não exclua usuários, não rode limpezas de contas inativas** (User retention, LDAP, scripts) e reative o app assim que possível (`occ app:enable bimcde`). Ao ser desativado, o app grava `app.disabled` na auditoria e uma mensagem **crítica** no log (Administração › Registro). Ver a seção 7.2.
> - **Antes de atualizar** o Nextcloud ou o app, faça backup do banco de dados, dos dados e do `config.php`, **juntos**, e teste a restauração. Backup e restauração de só uma parte não funcionam.

## 1. O que é a conta

A conta de serviço guarda os arquivos de todas as obras, na pasta `CDE/<CÓDIGO>` da home dela. As pessoas não entram nessa pasta: o acesso chega a cada uma por compartilhamentos e grupos `bimcde-*` que o app gerencia, e aparece como montagem na home de cada membro.

- O UID padrão é `cde`. Ele é guardado na configuração do app (`service_account`).
- A conta **fica ativa**. Desativá-la esconde as obras, por isso o app não faz isso.
- A conta **não é participante** de nenhuma obra e não deve ser usada para entrar no sistema.

## 2. Como protegê-la

Rode, como o usuário do servidor web:

```
sudo -u www-data php occ bimcde:service-account:harden
```

O comando faz o seguinte:

1. troca a senha por uma senha aleatória de 64 caracteres e **descarta** essa senha: ela não é mostrada nem gravada, e não há como recuperá-la;
2. remove o e-mail da conta;
3. revoga todos os tokens da conta (app passwords e sessões);
4. inclui a conta na lista de contas protegidas (`protected_accounts`), o que bloqueia o login dela;
5. grava uma impressão digital da senha e o horário do último login, para o setup check perceber uma mudança depois.

O comando pode ser repetido sem prejuízo. Ele não desativa a conta.

Depois da proteção, um job de hora em hora (`RevokeProtectedTokensJob`) revoga de novo os tokens que tenham aparecido.

## 3. O que o bloqueio de login cobre e o que não cobre

**Cobre:** tentativas de login com a conta protegida pelo formulário web, Basic auth (com senha ou app password), `Authorization: Bearer`, cookie "lembrar-me" e login flow v2. A recusa acontece antes da conferência da senha, então a resposta é a mesma com senha certa ou errada.

**Não cobre:**

- **ExApps do AppAPI:** agem como qualquer usuário, sem passar pelo login. O setup check avisa se o `app_api` estiver ativo.
- **`occ`** e o acesso direto ao disco ou ao banco. Quem tem acesso ao servidor tem poder total.
- **App desativado:** os bloqueios deixam de valer. Restam a senha descartada e os tokens revogados.
- **Criação de tokens:** não dá para impedir que um token seja criado (`occ user:auth-tokens:add`, webhooks). O bloqueio torna o token inútil para entrar, e o job o apaga.

**Códigos de resposta:** a recusa responde com código diferente conforme o canal. O WebDAV responde sempre 503; o formulário web e a OCS respondem 401, 500 ou 503. Se o seu monitoramento alerta com esses códigos, ajuste-o para não tratar tentativas nessa conta como falha do servidor.

**Registro:** cada tentativa recusada gera a entrada `account.login_blocked` na auditoria, no máximo uma por minuto para cada conta.

**Atraso:** uma mudança em `protected_accounts` pode levar até 3 segundos para valer no servidor web, por causa do cache local da configuração do app.

## 4. Como verificar

- `sudo -u www-data php occ setupchecks`: procure a verificação **"CDE BIM: conta de serviço e retenção de dados"**, da categoria de segurança. A mesma verificação aparece em Administração › Visão geral.
- `sudo -u www-data php occ user:auth-tokens:list cde`: a lista deve estar vazia.
- `sudo -u www-data php occ config:app:get bimcde protected_accounts`: a lista deve conter a conta protegida.

Não faça login com a conta para verificar. A checagem é feita pelos comandos acima.

## 5. Se o setup check acusar erro

| Mensagem (resumo) | O que fazer |
|---|---|
| A conta não existe | Restaure-a a partir do backup, junto com o banco. Não crie uma conta nova com o mesmo nome sem antes avaliar as consequências com a equipe. |
| A conta está desativada | Reative com `occ user:enable cde` e rode `occ bimcde:service-account:harden`. |
| Não é conta local (backend diferente de `Database`) | A conta de serviço deve ser local. Avalie com a equipe como ela foi configurada. |
| A conta está num grupo excluído de compartilhar | Retire-a desse grupo nas configurações de compartilhamento. Sem isso, o app não cria os compartilhamentos das obras. |
| Os apps `files_versions` ou `files_trashbin` estão desativados | Ative-os com `occ app:enable`. Sem eles, arquivos apagados ou sobrescritos não se recuperam. |
| A senha foi alterada depois da proteção, ou houve login depois dela | Trate como incidente. **Antes** de rodar o `harden` de novo, anote a data do último login e a auditoria, porque o comando grava uma nova linha de base e isso apaga a evidência. Depois, rode `occ bimcde:service-account:harden`. |
| Sem linha de base, ou login não bloqueado | Rode `occ bimcde:service-account:harden`. |
| Cota limitada | Use `sudo -u www-data php occ user:setting cde files quota none`. Com cota, as obras param de aceitar arquivos quando ela enche. |
| Retenção da lixeira ou das versões menor que 30 dias | Ajuste `trashbin_retention_obligation` ou `versions_retention_obligation` no `config.php`, com pelo menos 30 dias (por exemplo, `auto` ou `30, auto`). |
| AppAPI ativo | Avalie se o app é necessário. Um ExApp age como qualquer usuário e não passa pelo bloqueio de login. |
| Obra legada com a máscara ligada | Atualize o app antes do servidor, e migre a obra para a estrutura ISO (ver [`occ.md`](occ.md)). |
| Nenhum teste de restauração do backup registrado, ou o último há mais de 180 dias | Faça o teste de restauração (seção 7.4) e rode `occ bimcde:backup:mark-verified`. |
| Retenção `auto` da lixeira ou das versões | Defina a retenção recomendada (seção 7.6). |

Depois de corrigir, rode `occ setupchecks` de novo.

## 6. Obra sensível

Uma obra sensível não aceita novos links públicos, compartilhamento por e-mail, compartilhamento federado, nem compartilhamento por Teams, Talk ou Deck dentro da pasta da obra. Compartilhar com usuários e grupos do próprio servidor continua possível.

```
sudo -u www-data php occ bimcde:project:sensitive OBR1            # só mostra
sudo -u www-data php occ bimcde:project:sensitive OBR1 --enable
sudo -u www-data php occ bimcde:project:sensitive OBR1 --disable
```

- As tentativas recusadas aparecem na auditoria da obra (`share.blocked_sensitive`), e a pessoa vê a mensagem explicando a recusa.
- Ao ligar o modo, o comando **lista os compartilhamentos externos que já existem**. Eles não são removidos automaticamente, e deixam de poder ser editados: só podem ser excluídos. Revise a lista e exclua os que não devem continuar.
- Se a checagem falhar por qualquer motivo, a recusa é aplicada (falha segura). Se a pasta de uma obra sensível não for encontrada, só essa obra é ignorada (registrada no log) e o setup check avisa.
- Só compartilhamentos com usuários e grupos do próprio servidor passam; qualquer outro tipo de destinatário (inclusive os criados por outros apps) é recusado.
- O link de **download direto** (`remote.php/direct/…`) de um arquivo da obra também é recusado.
- Limites conhecidos: os compartilhamentos que o comando lista cobrem usuário, grupo, link, e-mail e federado; confira à mão, nas configurações de compartilhamento, os de Teams, Talk, Deck e os links em pastas **acima** da pasta da obra criados antes de ligar o modo. Copiar uma obra legada sensível para uma obra ISO (`migrate-legacy`) **não** leva o modo sensível: ligue-o de novo na obra de destino.

## 7. O que a trava de exclusão cobre

A trava impede que a conta de serviço e as contas listadas em `protected_accounts` sejam excluídas. Como a conta de serviço guarda os arquivos de todas as obras, a exclusão dela apagaria esses arquivos. A trava é uma proteção contra erro, não substitui o backup (seção 7.4).

### 7.1 O que a trava cobre

- **Exclusão pela interface de usuários, pela API OCS de provisionamento e pelo `occ user:delete`.** A exclusão de uma conta protegida é abortada antes de qualquer efeito. A mensagem traduzida é "This account holds the files of the CDE projects and is protected against deletion." (em português, a tradução do app). Na API OCS a resposta é HTTP 403; no `occ user:delete` o comando falha; na interface de usuários aparece o erro.
- **Contas protegidas:** a conta de serviço é sempre protegida. As demais entram quando estão na lista `protected_accounts`. Também é protegida a conta dona de qualquer obra (obra legada registrada com `import-legacy`): excluí-la apagaria os arquivos da obra.
- **Auditoria e aviso:** cada tentativa recusada fica na auditoria (`account.deletion_blocked`), e os administradores do Nextcloud recebem uma notificação.

A trava roda com a maior prioridade do evento de exclusão de usuário, antes da limpeza da lixeira e dos arquivos feita pelo próprio Nextcloud. Quando ela aborta, nada é apagado.

### 7.2 O que a trava não cobre

- **Transferência de propriedade:** `occ files:transfer-ownership` da conta dona move os dados para outra conta; não apaga. Não há evento antes do fato, então a trava não tem como impedi-lo. Os dados continuam existindo, e a verificação de integridade dos arquivos (`occ bimcde:integrity:verify`, também diária; ver [`../../integrity.md`](../../integrity.md)) detecta a mudança: os arquivos das áreas controladas deixam de ser encontrados (`missing`).
- **Acesso direto ao disco ou ao banco de dados:** quem tem acesso ao servidor pode apagar arquivos ou registros sem passar pelo Nextcloud.
- **App `bimcde` desativado:** sem o app, a trava deixa de existir, e `occ user:delete cde` (ou a exclusão pela interface de usuários) **apaga os arquivos de todas as obras**. Não há mitigação possível dentro do app: o Nextcloud só avisa os apps carregados, e não existe configuração do núcleo que impeça a exclusão de uma conta. O que o app faz é deixar rastro: ao ser desativado pela interface ou por `occ app:disable`, grava `app.disabled` na auditoria (com quem desativou e as contas que ficaram sem proteção) e uma mensagem crítica no log. A desativação automática numa atualização do Nextcloud pode não gerar esses registros. Enquanto o app estiver desativado, a única proteção é a disciplina dos administradores e o backup (seção 7.4).
- **Exclusões feitas por apps externos** que removam o usuário sem passar por `User::delete()`.
- **Exclusão pelo backend externo** (LDAP ou SAML). A conta dona deve ser local; o setup check avisa quando não é.

### 7.3 Como destravar uma exclusão

Use este procedimento apenas quando a exclusão da conta protegida for uma decisão tomada e registrada. Ele é feito só pelo terminal do servidor, em duas etapas:

```
sudo -u www-data php occ bimcde:protection:unlock <conta> --reason "<motivo>"
sudo -u www-data php occ bimcde:protection:confirm <código>
```

- `--reason` é obrigatório e vai para a auditoria (`account.unlock_requested`). A liberação gera `account.deletion_allowed`.
- O primeiro comando imprime um código de 12 caracteres. O servidor guarda só o hash do código.
- O segundo comando confirma o código e libera a exclusão por **10 minutos**.
- A liberação vale para **uma** exclusão dessa conta. Qualquer tentativa de exclusão, com sucesso ou não, consome a liberação.
- Liberação de outra conta, liberação expirada ou já usada não vale.
- Se a exclusão for feita pela interface web ou pela API (e não pelo `occ user:delete`), espere uns 4 segundos depois do `confirm`: o servidor web guarda a configuração do app em cache local por 3 s.

Depois da exclusão, ou se a liberação expirar, a trava volta a valer sem nenhum comando adicional.

### 7.4 Backup e restauração

O backup é obrigatório e é a única proteção contra perda definitiva de arquivos.

- Faça o backup do **banco de dados**, do **diretório de dados** e do **`config.php`** no mesmo momento e guarde os três juntos. Backup e restauração de só uma parte não funcionam.
- Teste a restauração em uma instância separada (descartável), e não na produção. Repita o teste pelo menos a cada 180 dias.
- Antes de atualizar o Nextcloud ou o app, faça o backup e confirme que ele pode ser restaurado.
- Depois de cada teste de restauração bem-sucedido, registre a data:

```
sudo -u www-data php occ bimcde:backup:mark-verified
```

O setup check "CDE BIM: backup restoration test" avisa se nenhum teste foi registrado ou se o último tem mais de 180 dias.

Para recuperar uma pasta de obra apagada, veja a seção de restauração do [runbook](../../runbook.md).

### 7.5 Grupo `bimcde-protegidos` e User retention

- `occ bimcde:service-account:harden` cria o grupo `bimcde-protegidos` e inclui a conta de serviço nele.
- Se o app **User retention** (remoção automática de contas inativas) estiver ativo, o setup check avisa. Exclua o grupo `bimcde-protegidos` da política de remoção desse app.
- A conta dona deve ser local (seção 5).

### 7.6 Retenção da lixeira e das versões

- Com a retenção `auto`, o Nextcloud pode apagar itens da lixeira ou versões de qualquer idade para liberar espaço. Por isso o setup check avisa quando `trashbin_retention_obligation` ou `versions_retention_obligation` é `auto` ou tem `auto` em uma das pontas.
- Valor recomendado para a lixeira, com no mínimo 90 dias e sem purga por espaço:

```
sudo -u www-data php occ config:system:set trashbin_retention_obligation --value="90, 365"
```

- Não defina `trashbin_size` para a conta de serviço. Com esse valor, o limite da lixeira da conta passa a ser o valor definido, e um valor pequeno esvazia a lixeira das obras.
- A política das versões deve ser definida com a equipe, conforme o controle documental da obra.
- O que um membro exclui numa obra vai para a lixeira da conta de serviço e também deixa uma cópia na lixeira pessoal do membro. Essa cópia continua com o membro mesmo depois que ele sai da equipe. Essa limitação está registrada e a decisão sobre ela está pendente.
