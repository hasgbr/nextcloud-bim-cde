# Segurança — modelo de ameaças e decisões (etapa 7.2)

Este documento resume o que o app protege, como isso é verificado de forma automática e o que fica aceito de forma consciente. A revisão independente da etapa 7.2 (N3) está em [`docs/research/review-7.2.md`](research/review-7.2.md) e o relatório de testes em [`docs/test-reports/7.2.md`](test-reports/7.2.md).

## Superfície
- O app **não tem API externa** (decisão D5 do plano): nenhuma rota pública (`PublicPage`), nenhum CORS e nenhum acesso anônimo. As rotas servem à própria interface, com sessão do Nextcloud e proteção CSRF; o `requesttoken` só é dispensado em três GET de navegação sem efeito colateral (a página do app, o visualizador e a imagem de um ponto de vista).
- Como em qualquer rota de app do Nextcloud, o núcleo também aceita **senha de aplicativo** no cabeçalho `Authorization` e dispensa o CSRF quando a requisição traz `OCS-APIRequest: true` (o cabeçalho personalizado exige *preflight* de CORS, então um site de terceiros não consegue usá-lo). A autorização por obra, papel e equipe vale do mesmo jeito. Isso **não** é uma API suportada: não há contrato, versão nem garantia de compatibilidade.
- Toda rota que altera dados, importa, exporta ou transmite arquivo tem limite de taxa por usuário (`#[UserRateLimit]`). As rotas de configuração inicial (Administração › CDE BIM) são só de administradores do Nextcloud e pedem a **confirmação da senha** (`#[PasswordConfirmationRequired]`).

## Controles verificados automaticamente
| Controle | Teste |
|---|---|
| Nenhuma rota com `PublicPage`, `CORS`, `AnonRateLimit`; `NoCSRFRequired` só nas três páginas GET da lista revisada; só o `SetupController` é restrito a administradores; toda rota que altera dados, importa, exporta ou transmite conteúdo tem `UserRateLimit`; nenhuma URL recebe caminho de arquivo | `tests/Unit/Security/RouteSecurityTest.php` (descobre as rotas por reflexão: uma rota nova entra sozinha) |
| IDOR: todas as rotas de obra ou de arquivo, chamadas por quem não participa de nenhuma obra e por administrador de **outra** obra, respondem 403/404 e **a mesma resposta** para uma obra que existe e uma que não existe (ninguém descobre códigos de obra por tentativa) | `tests/Server/Api/CrossProjectAccessTest.php` |
| Cada recurso (apontamento, comentário, ponto de vista, revisão, pacote, entregável, participação, contêiner) confere a obra da URL | testes de cada API + revisão N3 |
| zip-slip, zip-bomb e XML hostil (DOCTYPE/ENTITY, UTF-16) na importação `.bcfzip` e `.xlsx` | `BcfPackageTest`, `BcfReaderTest`, `XlsxTest` |
| Fórmulas em CSV/XLSX exportados são texto (prefixo `'`) | `CsvTest`, `XlsxTest` |
| Comentários e descrições nunca são renderizados como HTML (nenhum `v-html`/`innerHTML` com dado do usuário) | revisão N3 + lint |

## Decisões aceitas (e por quê)
- **Administrador da obra é um papel de confiança.** Quem recebe esse papel pode incluir qualquer usuário ou grupo do servidor como membro e distingue "existe"/"não existe" ao tentar. Quem cria obras é escolhido pelo administrador do Nextcloud (Administração › CDE BIM › Quem pode criar obras). Se a sua política exige que as restrições de compartilhamento por grupo valham aqui, limite quem pode criar obras.
- **Cache de fragments compartilhado (R-12).** Um membro com escrita no arquivo do WIP pode alimentar o cache que os colegas do mesmo arquivo veem no visualizador. Fica restrito ao WIP da equipe (as cópias em Compartilhado e Publicado só são gravadas por administradores e líderes), registrado na auditoria (`fragments.shared_stored`), e o visualizador oferece "Recarregar do IFC original". A decisão de aprovar um contêiner nunca se baseia no cache: a revisão usa o arquivo congelado e o checklist automático lê o IFC.
- **Unicidade do ID do contêiner no plano de entregas.** O ID é único na obra; uma importação que colide com um item de outra equipe recebe um erro. Isso revela, no máximo, que o ID já está em uso, e o próprio ID aparece para todos os membros nas áreas Compartilhado, Publicado e Arquivado.
- **Senha de aplicativo.** O administrador do Nextcloud controla a emissão de senhas de aplicativo (e pode exigir 2FA); o app não cria credenciais próprias.
