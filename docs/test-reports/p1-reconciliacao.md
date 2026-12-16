# P.1 — Reconciliação ao reabilitar ou atualizar o app

Data: 2026-12-15 · Branch: `claude/project-thread-ro8xah-p1` (sobre o PR #72, que traz o `AppDisabledListener`)

| Cenário | Teste |
|---|---|
| Origem da janela: evento de desativação, sinal antigo do cron, atualização comum, sem sinal, data futura | `tests/Unit/Service/ReconciliationWindowTest.php` |
| Varredura de obra legada: só o que mudou, pastas antigas não são abertas, áreas fora das equipes marcadas, limite da lista | `tests/Unit/Service/LegacyChangeScannerTest.php` |
| Desativação grava `disabled_at` | `tests/Unit/Listener/AppDisabledListenerTest.php` |
| Obra ISO com grupo gerenciado alterado "no intervalo": agendamento, job na fila, setup check info → aviso → sucesso após `--ack`, grupo corrigido | `tests/Server/ReconciliationTest.php::testAnIsoProjectIsRepairedAfterTheWindow` |
| Obra legada: arquivos alterados na janela listados pelo `occ bimcde:reconcile --since --json`, nada desfeito, saída 1 | `ReconciliationTest::testLegacyChangesInTheWindowAreListedForReview` |

O ciclo real (desativar o app, mexer, reativar) não roda na suíte (derrubaria os demais testes); está no bloco P do `docs/qa-manual.md`.

Execução local: `composer run lint`, `cs:check`, `test:unit`, `l10n:check` ok. Psalm e testes de servidor ficam com o CI.
