# Correções da revisão do roteiro de QA (C5c, C5g, C7b, F13, P2b)

Data: 2026-12-15 · Branch: `claude/project-thread-ro8xah`

## O que mudou
| Item do QA | Correção | Teste |
|---|---|---|
| C5c — gestor não se acha no seletor | Botão **Adicionar a mim mesmo** e própria conta no topo da busca (`withSelf`) | `src/services/principals.spec.ts` |
| C5g — último administrador | `MemberService::end` recusa (CONFLICT) encerrar a última participação `admin` que ainda vale para uma conta habilitada; interface desabilita o botão; API 409; `occ` saída 1 | `tests/Unit/Service/MemberServiceTest.php`, `tests/Server/Api/ProjectsApiTest.php`, `tests/Server/Command/CommandsTest.php` |
| C7b — motivo só na interface | Motivo obrigatório no serviço (400 na API) e `--reason` obrigatório no `occ` | mesmos testes |
| F13 — rotas fora do OCS e senha de aplicativo | Documentação (`docs/api.md`, "Autenticação"); comportamento do núcleo mantido, coerente com `docs/security.md` | — |
| P2b — conta `cde` com o app desativado | `AppDisabledListener`: auditoria `app.disabled` + log crítico; aviso em destaque no guia do administrador e no runbook. Não há trava possível | `tests/Unit/Listener/AppDisabledListenerTest.php` |

## Execução local
- `composer run lint`, `composer run cs:check`, `composer run test:unit` (964 testes, 4 pulados): ok.
- `composer run psalm`: pulado localmente (PHP 8.3.6 < 8.3.16); fica com o CI.
- `npm run lint` (0 erros), `npm run test` (193 testes), `npm run build`, `npm run l10n:check`: ok.
- Testes de servidor (`tests/Server`): sem instância do Nextcloud neste ambiente; ficam com o workflow Integration.
