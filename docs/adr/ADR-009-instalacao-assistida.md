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

## Adendo (2026-12-15) — plano B para o uid ocupado (P.2)
- **Contexto:** com a conta `cde` já pertencendo a uma pessoa, a instalação parava em "adotar", que tiraria a senha e bloquearia o login dessa pessoa.
- **Decisão:** no passo de instalação, se a conta existe, não foi criada pelo app, não está protegida, o administrador **não** gravou `service_account` e nenhuma obra a tem como dona, o app cria e protege a primeira conta livre entre `<uid>-bim`, `<uid>-bim-2`… (até 20), grava esse uid em `service_account` e o uid original em `service_account_fallback_from`. A conta existente não é tocada. A mesma troca existe como ação explícita (botão "Criar outra conta de serviço", `occ bimcde:setup --alternative-account`) para quem instalou antes, e pode ser desfeita ("Usar \"cde\" no lugar", `--use-existing-account`), que adota a conta original. Nenhuma das duas é possível depois que uma obra guarda arquivos na conta em uso.
- **Auditoria:** `setup.account_fallback` (objeto: a conta nova; `taken`: a ocupada) e `setup.account_reverted`.
- **Consequências:** uma conta `cde` preparada de propósito antes da instalação (com arquivos) também vira `cde-bim` na ativação; o administrador desfaz pela tela antes de criar obras. A decisão do passo de instalação é uma função pura (`AppSetup::installDecision`) testada em todas as combinações. A conta alternativa que deixa de ser usada continua protegida; para excluí-la, a destrava em duas etapas do guia.
