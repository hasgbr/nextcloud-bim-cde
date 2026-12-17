# AGENTS.md — Regras para agentes que trabalham neste repositório

> Leia **antes de qualquer tarefa**: este arquivo, `docs/PLANO.md` (plano completo), `docs/regras-de-trabalho.md` (acordo de trabalho: erros e lições, PRs e merge, comandos, interface, FPM, dados reais), `PROGRESS.md` e `LESSONS.md`.
> As seções abaixo são cópias literais do plano (§0.4–0.7 e §R). Em caso de divergência, `docs/PLANO.md` prevalece.

### 0.4 Protocolo do agente executor (vale para TODAS as etapas)
1. **Antes de começar:** ler este plano, `AGENTS.md`, `PROGRESS.md` e `LESSONS.md`. Executar `dev/start.sh` para subir os serviços, porque o container é efêmero.
2. **Durante a etapa:**
   - trabalhar numa branch `etapa/<n.m>-<slug>`;
   - commits pequenos com prefixo `[n.m]`;
   - não adicionar dependências fora das listadas sem registrar a justificativa em `docs/adr/`.
3. **Itens "Pesquisa obrigatória":** antes de codificar, ler a fonte indicada (código do servidor NC 35 em `/var/www/nextcloud`, `node_modules/*.d.ts`, specs da buildingSMART) e registrar o achado em `docs/research/<tema>.md`, com caminho do arquivo e nome da classe ou método. **Nunca inventar nomes de API.**
4. **Definição de pronto global (DoD) — em toda etapa:**
   - `composer run lint && composer run cs:check && composer run psalm && composer run test:unit` passam;
   - `npm run lint && npm run test && npm run build` passam;
   - `npm run l10n:check` passa (nenhuma string sem tradução pt_BR);
   - os testes específicos da etapa passam, com saída salva em `docs/test-reports/<n.m>.md` (comando, data, resultado, observações);
   - a documentação da etapa está completa conforme o §0.7, e o hook de privacidade do §0.5 passou;
   - `PROGRESS.md` está marcado;
   - `LESSONS.md` recebeu uma entrada, mesmo que seja "nenhuma lição nova";
   - commit feito e branch enviada ao remoto.
5. **Escalar (parar e pedir ao usuário ou a um modelo mais forte) quando:**
   - um teste falha após 3 tentativas de correção com hipóteses diferentes;
   - for preciso mudar o modelo de dados já migrado, o contrato de API ou o comportamento de permissão;
   - houver qualquer dúvida de segurança (permissão, autenticação, CSRF, path traversal);
   - qualquer alteração na máscara de storage depois do ADR-001;
   - for necessária uma API do Nextcloud marcada `@internal` ou `@deprecated`.
6. **Formato de entrada em `LESSONS.md`:**
   ```
   ## [n.m] Título curto — AAAA-MM-DD
   Contexto: … | Problema: … | Causa raiz: … | Solução: … | Como evitar: … | Arquivos: …
   ```
7. **Segurança, sempre:**
   - todo endpoint verifica se o usuário pertence à obra e qual papel tem (`ProjectAccessService::assert*`);
   - nunca confiar em `fileId` ou caminho vindos do cliente sem resolver via `IRootFolder->getUserFolder($uid)->getById()`;
   - sem SQL concatenado (só QueryBuilder);
   - atributos `#[NoAdminRequired]` apenas quando necessário;
   - `#[NoCSRFRequired]` só em endpoints de API com token.

### 0.5 Repositório PÚBLICO — privacidade (regra bloqueante)
O repositório GitHub será público. É **proibido** commitar:
- nome, e-mail, telefone, empresa ou clientes do usuário;
- nomes reais de obras, endereços, estruturas de pasta reais ou prints do servidor de produção;
- URLs ou hosts internos;
- credenciais, tokens, chave de assinatura da App Store, `.nc-dev-credentials` ou `config.php`;
- PDFs ou trechos literais de normas ABNT/ISO;
- fixtures sem licença clara.

**Controles obrigatórios (etapa 0.1):**
1. `git config user.name "bimcde-dev"` e `user.email` = endereço *noreply* do GitHub fornecido pelo usuário. Nunca usar o e-mail pessoal. Conferir com `git log --format='%an %ae'` antes de cada push.
2. Hook `pre-commit` (versionado em `dev/hooks/`, instalado por `dev/install-hooks.sh`):
   - **gitleaks** (binário baixado do GitHub releases) em modo `protect --staged`;
   - script `dev/tools/forbidden-strings.sh`, que lê uma lista de termos proibidos de **`~/.config/bimcde/forbidden.txt` (fora do repo)**, preenchida pelo agente principal com os dados do usuário, e falha se algum aparecer no diff;
   - bloqueio de `*.pdf` fora de `tests/fixtures/` e de arquivos > 5 MB.
3. O CI repete gitleaks e a checagem de tamanho (sem a lista privada).
4. Todos os exemplos usam dados fictícios (`OBR1`, `Obra Exemplo`, `@example.test`).
5. Antes de tornar o repo público e a cada release: `gitleaks detect` no histórico inteiro, com o resultado em `docs/test-reports/`.

### 0.6 Roteamento de modelos (custo × benefício)
Regra geral: **o modelo barato executa o que o plano já especifica; o modelo caro decide e revisa o que é ambíguo, arriscado ou irreversível.**

| Nível | Modelo | Usar quando | Esforço |
|---|---|---|---|
| **N3 — Caro** | Opus | decisões de arquitetura e ADRs; leitura e interpretação de API **privada** do NC ou de spec ambígua (BCF-XML/fluxos OpenCDE); código de **segurança e integridade de dados** (máscara de storage, autorização, máquina de estados e transações de cópia, importação de zip); depuração após 3 falhas do N2; revisão de código ao fim de cada fase; análise de risco | alto |
| **N2 — Médio** | Sonnet | implementação padrão já especificada aqui (migrations, mappers, serviços, controllers, telas Vue, testes de integração e e2e, conversores BCF); pesquisas de API **pública** documentada; traduções pt_BR com o glossário | médio |
| **N1 — Barato** | Haiku | boilerplate e repetição de padrão já existente no repo; correção de lint/format; preencher test-reports, PROGRESS e CHANGELOG; ajustes de texto e docs a partir de rascunho; fixtures e CSVs de teste; renomeações mecânicas | baixo |

**Gatilhos para SUBIR de nível (N1→N2 ou N2→N3):**
- 2 falhas seguidas no mesmo teste (N1) ou 3 (N2);
- necessidade de criar algo não descrito no plano;
- qualquer código em `lib/Storage/`, `lib/Workflow/`, `lib/OpenCde/Auth*`, `lib/Bcf/Import/` ou `*AccessService*`;
- mensagens de erro do NC envolvendo locking, cache de arquivos ou permissões;
- divergência entre spec e implementação de referência;
- mudança de schema já migrado.

**Gatilhos para DESCER de nível:**
- etapa com especificação fechada e um exemplo análogo já no repo → N1 ou N2;
- após o ADR aprovado, a implementação mecânica passa para N2;
- documentação derivada de código pronto → N1.

**Revisão obrigatória por N3:** ao fim das etapas 0.4, 0.9, 1.3, 1.6, 1.10, 3.7, 5.3, 5.5, 7.2 e ao fim de cada fase (`/code-review high` + `/security-review` quando aplicável).

**Atribuição por etapa:** ver a coluna "Modelo" no mapa de fases (§0.8) e o cabeçalho de cada etapa (`[N1]`, `[N2]`, `[N3]`; quando há dois, o primeiro implementa e o segundo revisa).

### 0.7 Política de documentação (sempre completa)
A documentação é parte do DoD. Uma etapa **não está pronta** sem:
1. **Código:** PHPDoc em toda classe e método público (o que faz, parâmetros, exceções, efeitos colaterais) e TSDoc nos módulos de `src/`. Comentário explicando o *porquê* em qualquer trecho não óbvio (especialmente na máscara e no workflow).
2. **API:** `openapi.json` regenerado (OCS) e `docs/api.md` atualizado (rotas internas usadas pela UI, com exemplos usando dados fictícios; deixar explícito que **não** é API pública).
3. **Decisões:** ADR em `docs/adr/ADR-NNN-*.md` (contexto, opções, decisão, consequências) para toda escolha não prevista neste plano.
4. **Usuário e administrador:** `docs/user-guide/{pt_BR,en}/` e `docs/admin-guide/{pt_BR,en}/` atualizados a cada funcionalidade visível, com prints da instância de dev com dados fictícios.
5. **Operação:** `docs/runbook.md`, cobrindo backup/restauração (banco + arquivos juntos), verificação de integridade, reparo (`bimcde:repair`), troubleshooting de permissões (`bimcde:access:check`) e upgrade do Nextcloud.
6. **Rastreabilidade:** `docs/iso-requirements.md` mantém a matriz requisito → etapa → teste que comprova.
7. **Registro:** `docs/test-reports/<etapa>.md`, `PROGRESS.md`, `LESSONS.md` e `CHANGELOG.md` (Keep a Changelog).
8. Docs bilíngues: pt_BR e en têm o mesmo conteúdo. O lint `dev/tools/docs-parity.py` compara os títulos das seções.


## R. Análise crítica — riscos e brechas da abordagem de gestão de arquivos

Escalas: Prob. = probabilidade; Imp. = impacto (B/M/A = baixo/médio/alto).

### R.1 Riscos à integridade e disponibilidade dos dados
| ID | Risco / brecha | Prob. | Imp. | Mitigação no plano | Risco residual |
|---|---|---|---|---|---|
| R-01 | **Conta dona é ponto único de falha.** Se um admin excluir `cde`, o NC apaga todos os arquivos de todas as obras. | B | **A** | **Etapa 1.10: trava real.** O listener de prioridade máxima aborta a exclusão via UI, OCS e occ antes de qualquer efeito; destrava só em 2 etapas pelo terminal. Mais setup checks (retenção automática, backend local) e integridade (5.11). | Rotas não bloqueáveis: `transfer-ownership` (os dados são movidos, não apagados; detectado pela integridade) e acesso direto a disco ou banco. **Backup diário + teste de restauração continua obrigatório.** |
| R-02 | **Bypass do fluxo por quem acessa como `cde` ou por admin com acesso direto ao disco/DB.** Arquivos em C/P/A podem ser alterados fora do workflow. | B | A | Login da conta bloqueado (1.9); verificação de integridade com sha256 (5.11); auditoria com hash encadeado (5.10); recomendação do app `admin_audit` | Administradores do servidor sempre têm poder total; a auditoria só **detecta**, não impede. |
| R-03 | **Versões e lixeira nativas expiram** (`versions_retention_obligation`, `trashbin_retention_obligation`). As versões de WIP (`C01.03`) podem deixar de existir. | M | M | Revisões C/P/A são **cópias explícitas** em `03_ARQUIVADO` e não dependem de versões; o setup check alerta se versões ou lixeira estiverem desabilitadas; o guia recomenda a retenção | As versões de WIP **não são garantidas** pela norma nem pelo app (PR 1015 deixa a versão sob responsabilidade do contratado). Documentado. |
| R-04 | **Conteúdo revisado ≠ conteúdo aprovado.** O autor continua editando o WIP (pelo cliente de sync) depois de enviar para revisão. | A | A | **Corrigido:** congelamento em `_STAGING` no envio + conferência de sha256 (5.3) | — |
| R-05 | **Cópias grandes (centenas de MB) dentro da requisição HTTP** podem estourar timeout ou memória e deixar o estado parcial. | M | A | **Corrigido:** fila assíncrona idempotente acima de 50 MB, cópia em stream e compensação (5.3) | Latência depende do cron; exige cron do sistema configurado. |
| R-06 | **Crescimento de armazenamento.** Cada revisão vira cópia (WIP + C + P + A + versões automáticas ao sobrescrever). IFCs grandes multiplicam o uso. | A | M | Retenção configurável e relatório de uso por obra (5.6); o guia estima o espaço necessário; a cópia arquivada é a única cópia obrigatória | Custo de disco real; aceitar ou planejar storage. Sem deduplicação no NC. |
| R-07 | **Caminhos diferentes entre usuários** (mounts renomeados, sufixo "(2)") quebram referências relativas: xrefs DWG, IFC federado em ferramentas de autoria. | A | M | **Corrigido:** alvos padronizados em `/CDE/<CÓDIGO> – <área>` + repair que detecta divergência (1.3) | Usuários ainda podem renomear localmente. Treinamento + aviso. |
| R-08 | **Cliente de sync em pastas somente leitura** pode descartar ou restaurar uma edição local do usuário (perda do trabalho **local**, não do servidor). | M | M | Teste 11 do spike e teste na 1.3; guia do usuário explica "edite apenas no WIP"; o cliente marca as pastas como somente leitura | Comportamento depende da versão do cliente desktop; recomendar a versão mínima no guia. |
| R-09 | **Deriva entre banco do app e o sistema de arquivos ou shares** (restauração parcial de backup, edição manual de grupos, share "deixado" pelo usuário). | M | M | `bimcde:repair`, `consistency:check` e integridade (1.4, 5.11); runbook: backup e restore sempre de banco + dados juntos | — |
| R-10 | **Vazamento de nomes de obras** no autocompletar de compartilhamento ou nos nomes de grupos (ISO 19650-5). | M | M | Grupos com códigos neutros + recomendação `shareapi_only_share_with_group_members` (1.3); obra sensível bloqueia links e federação (1.9) | Configurações globais do NC estão fora do controle do app. |
| R-11 | **Máscara de storage (camada 2) é *fail-open*:** se o app for desabilitado (ex.: atualização para NC 36 com `max-version=35` desabilita o app automaticamente), os usuários das obras legadas voltam a ter **escrita total**. | M | A | ADR-001 registra; modo legado é **transitório** e recomenda-se migrar para a estrutura ISO; o guia de upgrade manda atualizar o app **antes** do NC | Por isso a camada 1 (shares nativos), que é *fail-safe*, é o modelo principal. |
| R-12 | **Envenenamento do cache de fragments** (um usuário envia um `.frag` falso que outros visualizam). | B | M | **Corrigido:** cache compartilhado só de quem tem escrita ou papel de gestão; demais ficam em cache por usuário (2.2) | — |
| R-13 | **Atribuição de autoria em importação BCF** (e-mails forjados no zip atribuem comentários a terceiros). | B | M | Marcar entradas importadas como "importado por X em data" (3.7); a autoria original fica como texto | — |
| R-14 | ~~Token OAuth2 sem escopo~~: **eliminado**. Não há API externa na v1. Fica um teste em 7.2 que garante que nenhuma rota pública, com CORS ou com token apareça. | — | — | — | Volta a ser avaliado só numa futura v2 com API. |
| R-15 | **Atividade nativa do Files mostra "cde" como autor** das cópias feitas pelo fluxo, o que pode confundir. | A | B | Provider de Activity próprio mostra o ator real (4.3); guia explica | — |

### R.2 Riscos de conformidade e processo
| ID | Risco / brecha | Mitigação |
|---|---|---|
| R-16 | **Controle de acesso por contêiner (ISO-04)** sem a máscara fica só no nível de pasta. | Área `RESTRITO/<nome>` com share e membros próprios. Contêineres sensíveis ficam lá; documentar a limitação. |
| R-17 | **Equipe de tarefa = organização + disciplina.** Duas empresas na mesma disciplina precisam de WIP separados. | Modelo `teams` permite várias equipes por disciplina (campo `organization`); o wizard pergunta. |
| R-18 | **Autoaprovação.** Uma equipe de uma pessoa só não tem um aprovador diferente do autor. | Configuração por obra "permitir autoaprovação" (padrão: não), com auditoria explícita quando usada. |
| R-19 | **LGPD.** O nome do usuário fica em registros imutáveis (auditoria, BCF). Conflita com pedidos de exclusão. | Registros guardam `uid`; o nome é resolvido na exibição; usuário excluído aparece como "usuário removido". Base legal (execução de contrato) documentada no guia do admin; export de dados pessoais via `occ`. |
| R-20 | **Usuários externos** (projetistas de outras empresas) precisam de conta no NC. | Guia: contas locais ou app Guests; nunca links públicos para WIP. Federação entre servidores fora do escopo v1. |
| R-21 | **Ferramentas de autoria colaborativa** (ex.: modelos centrais com worksharing, que exigem servidor de arquivos ou serviço próprio) não funcionam sobre sync/WebDAV. | Fora do escopo; o CDE recebe os **entregáveis** exportados (IFC, PDF, nativos). Documentado no guia do usuário. |
| R-22 | **Migração do legado** (pode ser grande) duplica o espaço e exige reconfigurar os clientes de sync dos usuários. | Migração por obra, `--dry-run`, cópia (nunca move), comparação de checksums, janela de corte e comunicação (runbook de migração). Depois da migração, a pasta legada fica somente leitura. |
| R-23 | **Dependência de API privada do NC** (máscara) e de versões fixas (`max-version`). | Isolamento em `lib/Storage/`; suíte de matriz rodada na beta de cada major; evitar a máscara quando possível. |
| R-24 | **Limites do navegador** para IFC muito grande (memória da aba). | Fragments + cache; aviso para arquivos acima de um limite; recomendação de federar por disciplina e pavimento. Meta e limite medidos na 2.2 e na 7.1. |
| R-26 | **Códigos de estado dependem do idioma** (pt C02 = en S02). Pode haver confusão entre equipes multilíngues e em documentos oficiais. | Banco neutro; documentos oficiais no idioma da obra; tooltip com o equivalente; busca aceita as duas formas (5.1). |
| R-25 | **Repositório público.** Vazamento de dados pessoais ou de clientes em código, docs, fixtures ou histórico git. | §0.5: hooks com gitleaks + lista privada de termos proibidos, identidade noreply, varredura do histórico a cada release. |

### R.3 O que esta abordagem garante (resumo para decisão)
- Os arquivos **sempre** ficam em pastas normais do Nextcloud, sem storage proprietário. Desinstalar o app não perde dados (só os metadados do banco, exportáveis em CSV, etapa 5.9).
- As permissões principais são **nativas** (shares de grupo): funcionam igual em web, WebDAV, desktop e mobile, e continuam valendo com o app desabilitado.
- Nenhuma operação do app **move ou apaga** arquivo de usuário. Todas as transições são cópias verificadas por checksum, com auditoria.
- Os pontos fracos remanescentes (R-01, R-02) dependem de **governança do servidor** (backup, administradores confiáveis) e ficam documentados de forma explícita.

