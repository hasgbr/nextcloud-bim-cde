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
| Unit (PHP) | `composer run test:unit` | 535 testes, 2347 asserções, OK |
| Servidor | `dev/tools/test-server.sh --filter 'SetupApiTest\|ServiceAccountCheckTest'` | 13 testes, 77 asserções, OK (mais 17 testes das classes de conta protegida e comandos, OK) |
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

## Revisão N3 (Opus) e resolução
Sem achados de gravidade alta. Corrigidos:
- **Médio 1:** `project_creators` aceitava grupos gerenciados `bimcde-*` (o filtro era só na tela): o servidor agora os recusa (400), e há teto de 50 grupos.
- **Médio 2:** o passo de instalação engolia falhas sem aviso: agora registra no log e mostra um aviso no terminal de quem ativa o app; uma conta criada pelo app e sem login é reconhecida (`provisioned_account`) e protegida sem a confirmação de "adotar".
- **Médio 3:** `retentionNeedsChange` tratava texto inválido (lido como 0 dia pelo Nextcloud) como seguro: agora só aceita `disabled` ou `auto`/inteiros; um número só e "mínimo maior que o máximo" continuam seguros (o Nextcloud os normaliza).
- **Baixos:** a retenção relê o valor depois de gravar (valor definido em outro arquivo ou variável de ambiente vira erro claro) e grava o valor anterior na auditoria; a adoção grava `setup.account_adopted`; o ator sem sessão é `system`; corpo com itens que não são texto devolve 400; grupo já excluído que constava na lista não trava o "Salvar".
- **Lacunas de teste** cobertas: grupos `bimcde-*`, retenção inválida, conta do app sem confirmação, 400 e 412 (sem token CSRF). Sub-administrador (grupo delegado) não foi testado: as rotas não são delegáveis (sem `AuthorizedAdminSetting`).
