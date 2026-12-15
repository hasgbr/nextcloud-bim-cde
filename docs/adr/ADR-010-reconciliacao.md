# ADR-010 — Reconciliação ao reabilitar ou atualizar o app (P.1)

- **Status:** proposto (2026-12-15)

## Contexto
Quando o app fica desativado (travamento, ou o Nextcloud o desabilita numa atualização por `max-version`), nada do que acontece passa pela auditoria nem pela sincronização de grupos, e a máscara das obras legadas some (R-11, *fail-open*). Antes, ao reabilitar, o administrador precisava lembrar de rodar `consistency:check`, `repair` e `integrity:verify`, e as obras legadas não eram olhadas (`repair` as ignora).

## Opções consideradas
1. **Só documentar** os comandos no runbook.
2. **Reconciliar dentro da requisição que reabilita o app.** Simples, mas a verificação de integridade pode demorar e travar a ativação.
3. **Registrar a janela na ativação e reconciliar no cron**, com um comando para rodar na hora.

## Decisão
- Opção 3.
- **Passo `post-migration`** (`ReconcileAfterEnable`): o Nextcloud o roda a cada `occ app:enable` (ou ativação pela interface) de um app já instalado e a cada atualização do app (`Installer::installAppLastSteps`, NC 35). Ele grava a janela, a auditoria `app.reenabled` e agenda `ReconcileJob` (fila). Nunca falha a ativação.
- **Janela:** começa em `disabled_at`, que o `AppDisabledListener` grava quando a desativação passa pelo app, ou, na falta dele, no último sinal do `HeartbeatJob` (a cada 15 min) quando ele tem mais de 1 hora (desativação automática numa atualização não avisa o app). Sem indício, a reconciliação roda igual, só sem varrer as legadas.
- **Obras ISO:** `repair` **corrigindo** (pastas, grupos, compartilhamentos e membros voltam ao que as participações dizem) e a verificação de integridade normal (a do job diário, que já avisa os administradores da obra).
- **Obras legadas:** não há o que reconstruir (o app não gerencia a estrutura delas). Lista os arquivos alterados na janela, marcando os que ficam fora das pastas das equipes (áreas só leitura com a máscara). Nada é desfeito. A varredura só abre pastas com `mtime` dentro da janela (o Nextcloud propaga o `mtime` para cima). A máscara volta no estado gravado na obra: o app nunca a liga nem desliga sozinho.
- **Resultado:** resumo em `reconcile_last`, auditoria `app.reconciled`, notificação aos administradores do Nextcloud quando houve janela ou algo a conferir, e um setup check que mostra o resumo até `occ bimcde:reconcile --ack`.
- `occ bimcde:reconcile [obra] [--since=…] [--ack] [--json]` roda na hora.

## Consequências
- Mudanças de grupos gerenciados feitas no intervalo são desfeitas automaticamente no próximo cron depois da reativação (o mesmo que `repair` faria). Quem fez a mudança de propósito precisa refazê-la pelas participações.
- Não se sabe **quem** alterou arquivos das obras legadas no intervalo (o app não estava lá para registrar); o app de atividade do Nextcloud ou o `admin_audit` podem ajudar.
- A primeira atualização depois desta versão também agenda uma reconciliação (é um `post-migration`), sem janela: corrige o que houver nas obras ISO.
- O `access:check` por pessoa continua manual: ele explica o acesso de uma conta, não acha divergências sozinho.
