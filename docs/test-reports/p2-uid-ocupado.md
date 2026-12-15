# P.2 — Plano B para o uid da conta de serviço ocupado

Data: 2026-12-15 · Branch: `claude/project-thread-ro8xah-p2`

| Cenário | Teste |
|---|---|
| Decisão do passo de instalação em todas as combinações (desligado, conta ausente, criada pelo app, de uma pessoa com/sem uid configurado, com obras, já protegida) | `tests/Unit/Service/AppSetupTest.php::testInstallDecision` |
| Ordem e quantidade dos uids alternativos | `AppSetupTest::testAlternativeUids` |
| Conta de uma pessoa não é tocada; `<uid>-bim` criada, protegida e em uso; auditoria `setup.account_fallback`; voltar para a original a protege | `tests/Server/Api/SetupApiTest.php::testAPersonsAccountIsLeftAloneAndAnAlternativeIsCreated` |
| Alternativa também ocupada → `<uid>-bim-2`; repetir é recusado (idempotência) | `SetupApiTest::testTheNextFreeAlternativeIsUsedWhenTheFirstIsTaken` |
| Rotas novas só para administradores do Nextcloud | `SetupApiTest::testOnlyNextcloudAdministratorsReachTheSetupApi`, `RouteSecurityTest` |

Execução local: `composer run lint`, `cs:check`, `test:unit` (975), `npm run test`, `npm run build`, `l10n:check` ok. Psalm e testes de servidor ficam com o CI.
