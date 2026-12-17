# Matriz de permissões editável (ADR-011)

Data: 2026-12-17 · Branch: `claude/project-thread-ica5aq`

## O que mudou
| Item | Teste |
|---|---|
| Níveis, pisos, travas e áreas sensíveis (`AreaPermissions`) | `tests/Unit/Model/AreaPermissionsTest.php` |
| Grupos de papel (`ManagedGroups::role`, `forRole`) e rótulos | `tests/Unit/Service/ManagedGroupsTest.php`, `tests/Unit/Model/ProjectTemplateTest.php` |
| Rota `PUT /projects/{id}/permissions`: só admin, confirmação nas áreas sensíveis, limites fixos | `tests/Server/Api/PermissionsApiTest.php` |
| Efeito real no WebDAV (escrita dada e retirada, WIP alheio, auditoria, volta ao padrão) | `tests/Server/Service/ProjectCreationTest.php::testEditedPermissionsOverWebDav` |
| Migração do grupo `gestao` pelo `repair` | `tests/Server/Service/ProjectCreationTest.php::testRepairMigratesTheOldManagementGroup` |
| Tela: células editáveis só para o admin, diálogo de confirmação | `src/views/PermissionsTab.spec.ts` |

## Execução local
- `composer run lint`, `composer run cs:check`, `composer run test:unit`: ok.
- `composer run psalm`: pulado localmente (PHP 8.3.6 < 8.3.16); fica com o CI.
- `npm run lint` (0 erros), `npm run test` (196 testes), `npm run build`, `npm run l10n:check`: ok.
- Testes de servidor (`tests/Server`): sem instância do Nextcloud neste ambiente; ficam com o workflow Integration.
