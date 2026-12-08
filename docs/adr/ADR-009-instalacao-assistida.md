# ADR-009 — Instalação assistida: conta de serviço criada ao ativar o app, ações explícitas para o resto

- **Status:** aceito (2026-12-08)
- **Contexto:** o guia de instalação pedia ao administrador criar a conta de serviço com `occ user:add`, protegê-la com `occ bimcde:service-account:harden`, gravar `project_creators` e ajustar a retenção com `occ config:system:set`. São quatro passos fáceis de errar, e quem usa o app pela interface não deveria depender do terminal.

## Opções consideradas
1. **Só documentar melhor** os comandos atuais. Sem risco, mas sem ganho.
2. **Fazer tudo sozinho ao ativar o app** (conta, grupos de criadores, retenção). Prático, mas altera conta existente e o `config.php` sem pedir.
3. **Criar sozinho só o que é novo e seguro; o resto por ação explícita** (tela em Administração e `occ bimcde:setup`).

## Decisão
- Opção 3.
- **Criação automática:** um passo de instalação (`<repair-steps><install>`, só na primeira ativação) cria a conta de serviço **se ela não existir**, com senha aleatória de 64 caracteres descartada, e a protege na hora (`ServiceAccountHardening`). Nunca lança: se falhar, o setup check e a tela mostram o que falta. Pode ser desligada com `auto_provision=0`.
- **Conta que já existe nunca é tocada sozinha.** Protegê-la remove a senha e bloqueia o login, o que trancaria uma pessoa de fora. Só com ação explícita do administrador ("adotar": botão com confirmação na tela, `--adopt-account` no `occ`).
- **Quem cria obras** (`project_creators`) e **retenção** (`trashbin_retention_obligation`, `versions_retention_obligation`) são ações explícitas. A retenção só é trocada quando o valor atual é inseguro (curto demais ou que deixa o Nextcloud apagar por falta de espaço) e nunca por cima de um valor seguro.
- Uma só classe (`AppSetup`) serve o passo de instalação, o comando e a API (`/api/v1/setup`, só administradores do Nextcloud: as rotas não levam `NoAdminRequired`).
- O estado exibido tem quatro valores (`ok`, `todo`, `attention`, `info`) e a tela só mostra botões para o que o app consegue fazer.
- Grava auditoria (`setup.account_created`, `setup.creators_set`, `setup.retention_set`; o ator do passo de instalação é `install`).

## Consequências
- Uma instalação limpa chega a "pronto para criar obras" com a ativação do app mais, no máximo, dois cliques (retenção e grupos).
- A conta `cde` aparece na lista de usuários com o nome "CDE BIM service account" (estável, não traduzido, porque é um dado gravado).
- Em instalações com outro backend de usuários, a criação local não vale: desligue `auto_provision` e use uma conta local pelo `occ`.
- Alterar o `config.php` pela tela depende de ele ser gravável (`config_is_read_only` falso); caso contrário a tela só informa o valor a definir.
- O backup e o teste de restauração continuam **manuais** (setup check `BackupCheck`).
