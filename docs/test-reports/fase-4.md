# Relatório consolidado — Fase 4: notificações

- **Etapas:** 4.1 a 4.4 · **Ambiente:** Nextcloud 35.0.3 (instância de dev, contas fictícias do seed) · **App:** 0.4.0
- **Fontes:** `docs/test-reports/4.1.md` a `4.4.md`, `docs/research/review-fase-4.md`, `docs/notifications.md`, `PROGRESS.md`, `CHANGELOG.md`, `LESSONS.md`.
- **Regra deste documento:** números das etapas vêm dos relatórios de cada uma; os totais do fechamento foram medidos em 2026-12-06 e estão marcados como tal.

## 1. Resumo

- Barramento de eventos tipados e neutros de idioma, disparados pelos serviços depois de gravar; falha de ouvinte isolada; menções `@uid` lidas no servidor (4.1).
- Notificações do sino com texto no idioma de cada destinatário e link para o apontamento (4.2).
- Activity e e-mail: seis tipos escolhidos pelo usuário (e um sétimo, de prazo, na 4.4), digest no idioma do destinatário, `DeliveryPlanner` único para sino e Activity (4.3).
- Prazos: job que avisa 1 a 3 dias antes, no dia e depois do prazo, idempotente; widget do painel "Meus apontamentos e pendências" (4.4).
- Uma revisão N3 de fim de fase; os achados altos e médios foram corrigidos antes do fechamento (§5).

## 2. Tabela por etapa

| Etapa | PR | Entrega | Relatório |
|---|---|---|---|
| 4.1 | #39 | Eventos tipados, `EventBus`, `MentionParser` | [4.1.md](4.1.md) |
| 4.2 | #40 | Sino: `Notifier`, `NotificationListener`, `Recipients` | [4.2.md](4.2.md) |
| 4.3 | #41 | Activity + e-mail, `DeliveryPlanner`, `MessageBuilder` | [4.3.md](4.3.md) |
| 4.4 | #42 | `DueDatesJob`, `DueDateService`, widget do painel, migration `Version000400` | [4.4.md](4.4.md) |

## 3. Totais no fechamento (medidos em 2026-12-06)

| Suíte | Resultado |
|---|---|
| PHPUnit unit | 376 testes, 1853 asserções, OK |
| Vitest | 134 testes em 23 arquivos (sem mudança de interface na fase), OK |
| PHPUnit server (suíte completa) | 164 testes, 2209 asserções, OK, 2 pulados (cliente de sync e desempenho opcionais, como antes) |
| e2e Playwright | sem mudança de interface na fase; os 35 testes da fase 3 não foram alterados |
| Lint (PHP cs, ESLint), Psalm, l10n, `check-private-api`, `forbidden-strings` | OK |

## 4. Decisões de arquitetura da fase

- **Um só planejador de entregas** (`DeliveryPlanner`): quem recebe o quê é decidido num lugar e consumido pelo sino e pelo Activity, que não podem discordar. Eventos não carregam texto, só códigos e uids.
- **O texto é montado na leitura** (`MessageBuilder`), no idioma de quem lê. O banco guarda assunto e parâmetros, **incluindo o título do apontamento**; por isso, ao mostrar um aviso, o `Notifier`/`Provider` conferem de novo o acesso (achado F2).
- **Aviso de prazo idempotente por reserva:** chave única (apontamento, tipo, prazo) gravada antes do envio; janela de 7 dias para "venceu" (F3); reatribuir rearma (F7).
- O app Activity do NC 35 grava sempre e não filtra o fluxo pela escolha do usuário; só e-mail e push dependem dela.

## 5. Revisão N3

Revisão de fim de fase (Opus, `review-fase-4.md`): **não etiquetar sem F1, F2 e F3**; nenhum IDOR, nenhum XSS, regras de destinatário corretas no envio.

| Achado | Gravidade | Tratamento |
|---|---|---|
| F1 guias de instalação esvaziados por engano no commit da 4.4 | alta | corrigido (restaurados, com a linha nova); lição registrada |
| F2 título gravado no sino/Activity aparece a quem perdeu o acesso | média | corrigido (`Recipients::mayRead`, aviso some); docs corrigidas; teste novo |
| F3 "venceu" sem limite de idade gera rajada na atualização/importação | média | corrigido (`LATE_WINDOW_DAYS` = 7); testes novos |
| F4 "venceu" se repetia a cada ~181 dias | baixa | resolvido por F3 |
| F5 cache de papéis num `background-job:worker` (hipótese) | média | corrigido de forma barata (`clearCache()` a cada execução do job) |
| F6 sino e Activity sem isolamento entre si e entre destinatários | média | corrigido (try/catch por entrega + log); teste unitário novo |
| F7 reatribuir não rearma os avisos | baixa | corrigido (`DueNoticeResetListener`); teste novo |
| F8 intervalo de 24 h pode pular um dia | baixa | corrigido (intervalo de 6 h; job idempotente) |
| F9 prazo contado em UTC; regra de "vencido" da interface difere | informativo | documentado; **adiado** (usar o fuso do usuário) |
| F10 widget lia só os 200 mais novos | baixa | corrigido (consulta ordena por prazo) |
| F11 tirar e recolocar `@uid` ao editar reavisa | baixa | **adiado para 0.4.1** |
| F12 "encerrou a sua participação" com outra participação ativa | baixa | **adiado para 0.4.1** |
| F13 e-mail leva código e título | informativo | documentado (§3 de `notifications.md`) |
| F14 caixa "fluxo" que não faz nada | informativo | corrigido (`canChangeStream()` = false) |
| F15 teto de 500 pessoas por grupo sem log; entrega na requisição | informativo | **adiado** (entrega por fila na fase 7) |
| F16 menção não normaliza maiúsculas (hipótese, MySQL) | informativo | **adiado** |
| F17 situações finais próprias contam como abertas | informativo | documentado |
| T1–T5 (lacunas de teste) | baixa | T1, T2, T3, T4 e a reatribuição cobertos por testes novos; T5/T6 adiados |

## 6. Riscos e pontos incertos

- **Adiados para 0.4.1:** F11, F12, F15, F16 e T5/T6.
- O fuso do prazo é UTC (F9): perto da meia-noite do Brasil o "vence hoje" pode chegar na véspera à noite.
- O envio de sino e Activity acontece dentro da requisição que cria o apontamento; grupos muito grandes (500 pessoas) deixam a requisição lenta (F15).
- A conferência do digest por e-mail usa um receptor SMTP de teste local (`dev/tools/smtp-sink.py`); o CI não a executa. Entrega real depende do servidor de e-mail do administrador.

## 7. Pendências com o usuário

1. Criar a tag e a release **`v0.4`** (pré-lançamento) em GitHub › Releases, apontando para o commit de fechamento na `main`; o workflow `Release package` anexa `bimcde-0.4.0.tar.gz` e o `.sha256`. A criação de tags e releases é recusada (403) na sessão do agente.
2. Continuam pendentes `v0.3` (nova), `v0.2` e `v0.1-alpha` (sem arquivos): rodar Actions › Release package com cada tag.
