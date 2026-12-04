# Arquitetura

> Documento vivo. Atualizado a cada etapa que muda a estrutura. Decisões detalhadas ficam em [`adr/`](adr/).

## Visão geral
- App Nextcloud clássico (PHP 8.2+, `OCA\BimCde`) com frontend Vue 3 + `@nextcloud/vue` 9 (Vite).
- Alvo: Nextcloud 35. Sem dependência do app Group Folders.
- Os arquivos das obras ficam no storage normal de uma **conta dona** dedicada (`cde`). As permissões principais são **compartilhamentos nativos** criados e gerenciados pelo app (camada 1). Uma máscara de storage opcional (camada 2) depende do ADR-001.
- Transições de estado (ISO 19650) são **cópias verificadas por checksum**, executadas pelo app como a conta dona, com auditoria imutável.
- Não há API externa na v1. As rotas servem apenas à interface do próprio app (sessão + CSRF).

## Estrutura de código
_A preencher na etapa 0.5._

## Modelo de dados
_A preencher na etapa 1.1._

## Permissões
_A preencher nas etapas 1.3 e 1.6. Ver também `docs/permissions.md`._
