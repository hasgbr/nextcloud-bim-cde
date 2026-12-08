# Instalação assistida (I.1) — relatório de testes

Data: 2026-12-08 · Decisão: [ADR-009](../adr/ADR-009-instalacao-assistida.md)

## O que foi entregue
- Passo de instalação que cria e protege a conta de serviço **só se ela não existir** (`auto_provision=0` desliga).
- `occ bimcde:setup [--creators] [--retention] [--adopt-account]`.
- Tela **Administração › CDE BIM** (conta de serviço, quem cria obras, retenção) e rotas `/api/v1/setup*` só para administradores.
- CI e seed passam a desligar a criação automática (o seed cria `cde` com senha conhecida para a estrutura legada).

## Resultados
| Camada | Comando | Resultado |
|---|---|---|
| Unit (PHP) | `composer run test:unit` | 527 testes, 2339 asserções, OK |
| Servidor | `dev/tools/test-server.sh --filter SetupApiTest` | 7 testes, 55 asserções, OK |
| Vitest | `npx vitest run` | 189 testes, OK (6 novos em `AdminSetup.spec.ts`) |
| e2e | `npx playwright test tests/e2e/admin-setup.spec.ts` | 2 de 2 |
| Psalm / cs / lint / l10n | `composer run psalm` etc. | sem erros |

## Casos cobertos (servidor)
1. Conta ausente → criada, protegida (`status = ok`), sem e-mail; repetir devolve `already_ok`.
2. Conta existente de uma pessoa → recusada sem confirmação (a senha dela continua valendo); com `adopt` é protegida (a senha antiga deixa de valer).
3. Passo de instalação: criação desligada não cria; ligada cria e protege; repetir não muda nada nem lança.
4. Passo de instalação não toca numa conta existente (a senha continua valendo).
5. Grupos de criadores: grupo inexistente → `NOT_FOUND`; espaços e duplicatas limpos; lista vazia volta a "só administradores".
6. Retenção insegura (`auto`, `7, 30`) é trocada por `90, 365`; valor seguro (`60, 400`) não é tocado.
7. API: `arq1` e `gestor1` (não administradores) recebem 403 em todas as rotas; anônimo 401; `admin` lê o estado e busca grupos.

## Verificação manual (instância de dev, 2026-12-08)
- `app:enable` com a conta ausente criou `qasetup1` (nome "CDE BIM service account", grupo `bimcde-protegidos`, sem e-mail); com `auto_provision=0` não criou.
- `occ bimcde:setup` duas vezes: a segunda só informa; `--creators=admin --retention` gravou `90, 365` e terminou em "Configuração concluída."
- Contas e configurações de teste removidas depois (a exclusão exigiu `protection:unlock` + `confirm`, como esperado).

## Observações
- A suíte completa do servidor roda no CI (job Integration na `main`); aqui só as classes afetadas.
- O botão de retenção fica desabilitado quando `config_is_read_only` é verdadeiro (testado no componente).
