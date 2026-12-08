# Revisão N3 de segurança — etapa 7.2 (2026-12-08)

Revisão independente (Opus, somente leitura) do código na branch da etapa 7.2. Escopo: IDOR entre obras (inclusive quem participa de A e passa ids de B), papéis dentro da obra, injeção (SQL/OData, XML/XXE, CSV, zip), XSS, CSRF/CSP, cache de fragments e uploads, segredos e integridade, operações de arquivo da conta de serviço, vazamento de informação e APIs perigosas.

**Resultado:** nenhuma falha de severidade alta ou média com cenário concreto. A hipótese principal (confused-deputy entre obras) foi refutada em todas as rotas: cada recurso confere a obra da URL (apontamentos, comentários, pontos de vista, revisões, pacotes, entregáveis, participações, contêineres, arquivamento, histórico, relatório de participação). Itens abaixo, com a decisão.

| # | Severidade | Achado | Decisão |
|---|---|---|---|
| 1 | Baixa | As rotas OCS aceitam senha de aplicativo/Bearer sem sessão (o Nextcloud dispensa o CSRF com `OCS-APIRequest: true`), em desacordo com o texto da D5 | **Documentação corrigida** (D5 e `docs/security.md`). Mover para `FrontpageRoute` não muda nada: o núcleo aceita `Authorization` em qualquer rota. Não é explorável por CSRF (o cabeçalho exige *preflight*). A varredura de IDOR cobre as rotas OCS. |
| 2 | Baixa | Cache compartilhado de fragments (R-12): um membro com escrita no WIP pode forjar o cache visto pelos colegas | **Aceito e documentado.** Alcance restrito ao WIP, com auditoria e "Recarregar do original"; aprovações não dependem do cache. |
| 3 | Baixa | O dry-run da importação de entregáveis revela que um ID já está em uso por outra equipe | **Aceito.** O ID do contêiner é único na obra e visível a todos os membros nas áreas C/P/A; o mesmo conflito aparece na gravação. |
| 4 | Baixa | Corrida entre arquivar (cópia longa) e aprovar uma nova revisão: o registro de arquivo poderia ser da revisão anterior | **Corrigido.** `ContainerMapper::claimState` exige as revisões lidas no início; o arquivamento passa as suas. Teste: `ArchiveApiTest::testArchivingDoesNotClaimAContainerWhoseRevisionMovedDuringTheCopy`. |
| 5 | Observação | A barreira de DOCTYPE do XLSX não cobre UTF-16 (a regex roda em bytes) | **Corrigido.** `Xlsx::xml` recusa UTF-16/32 e codificações desconhecidas, como o `BcfPackage`. Testes em `XlsxTest`. (Sem `LIBXML_NOENT`/`DTDLOAD`, a entidade externa já não era carregada.) |
| 6 | Observação | As rotas de configuração inicial não pediam a senha do administrador | **Corrigido.** `#[PasswordConfirmationRequired]` nas três rotas que alteram dados; a tela chama `confirmPassword()` (`@nextcloud/password-confirmation` 6.2.1) antes. |
| 7 | Observação | Administrador de obra distingue "existe"/"não existe" ao incluir qualquer uid ou grupo e ignora a restrição de compartilhamento por grupo | **Aceito e documentado:** o papel é de confiança e quem cria obras é escolhido pelo administrador do Nextcloud. |

## Verificado, sem achado
IDOR e consistência 403/404; papéis (leitor, líder de outra equipe, autoaprovação bloqueada por padrão, obra encerrada); OData com lista fechada de campos e valores parametrizados; BCF com zip sem extração em disco, tetos de tamanho e razão de compressão, `LIBXML_NONET`; CSV com prefixo `'`; nomes em `Content-Disposition` saneados; XSS (nenhum `v-html`/`innerHTML`/`NcRichText` com dado de usuário; SVG por `createElementNS`); CSP do visualizador só na resposta do visualizador e sem `unsafe-eval`; uploads de fragments e snapshots validados; HMAC e `hash_equals` na auditoria, códigos com `ISecureRandom`; pastas a partir de códigos validados; `\OC\` só em `lib/Storage/`; sem `unserialize`, `eval`, `exec` nem requisição de URL.

## Não verificado pela revisão
Execução real (nada foi rodado: o comportamento do núcleo foi inferido da leitura), `MaskPolicy`/`ProjectMountResolver`, `GroupSyncService`, `LegacyService`, `RepairService` e os comandos `occ` só superficialmente; robustez do parser de `.frag` e do pdf.js diante de conteúdo hostil; corridas de `PackageService` só por leitura parcial. Os itens que têm teste automático estão em `docs/security.md`.
