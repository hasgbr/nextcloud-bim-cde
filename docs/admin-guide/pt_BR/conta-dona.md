# Conta dona das obras

> **ATENÇÃO:**
> - **Nunca exclua, desative nem transfira a conta de serviço** (padrão `cde`). Ela é dona dos arquivos de **todas** as obras: excluí-la apaga os arquivos; desativá-la esconde as obras dos membros.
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

A trava que impede a exclusão da conta de serviço e de arquivos das obras será entregue na etapa 1.10. Até lá, o app não impede essa exclusão: siga o aviso no início deste guia.
