# Plano de execução — App "CDE BIM" para Nextcloud 35

> Este documento é o **roteiro operacional** para um agente executor (modelo mais barato).
> Cada etapa traz: objetivo, pré-requisitos, tarefas, arquivos gerados, testes com o resultado esperado, critérios de aceite, documentação exigida e o registro de lições aprendidas.
> O agente executor **não toma decisões de arquitetura**. Quando algo não estiver previsto aqui, ele para e escala (ver §0.4).

---

## 0. Contexto, decisões e regras gerais

### 0.1 Contexto
- **Situação atual:** os arquivos das obras estão numa pasta de uma conta do Nextcloud compartilhada com os envolvidos. A produção roda **Nextcloud 35.0.3**. Não há permissões por disciplina.
- **Objetivo:** um app Nextcloud, publicável na App Store, que implemente um CDE conforme a ABNT NBR ISO 19650 (partes 1, 2, 4 e 5) e a ABNT PR 1015:2022, com:
  - estrutura de obra e equipes com permissões por disciplina;
  - fluxo de estados **Em andamento (E) → Compartilhado (C) → Publicado (P) → Arquivado (A)** em pt_BR, e **Work in progress (W) → Shared (S) → Published (P) → Archived (A)** em inglês. Nomes **e letras** seguem o idioma da interface de cada usuário;
  - metadados de contêiner;
  - visualizador IFC/PDF com as bibliotecas da That Open Company;
  - apontamentos (issues) em BCF sobre IFC e PDF;
  - notificações;
  - fluxos e modelo de dados **inspirados** nas specs buildingSMART (Foundation, BCF-API 3.0, Documents API 1.0), **sem expor API externa** nesta versão (decisão do usuário). A interoperabilidade é feita por arquivos (`.bcfzip`, CSV/XLSX).
- **Idiomas:** inglês nas strings-fonte e pt_BR completo, seguindo o idioma do usuário no Nextcloud. Outros idiomas entram como arquivos em `l10n/`.
- **Restrições do usuário:**
  - **não usar o app Group Folders** (houve perda de arquivos no passado);
  - o fluxo de status (nomes **e** letras dos códigos) aparece no idioma da interface do usuário: pt_BR conforme a PR 1015, en com os equivalentes em inglês, e outros idiomas via tradução;
  - o desenvolvimento usa uma instância nova do Nextcloud dentro desta VM.

### 0.2 Requisitos extraídos das normas (paráfrase; não copiar texto normativo para o repositório)
Os PDFs das normas são exemplares licenciados. **Nunca** commitar os PDFs nem trechos literais. Em `docs/iso-requirements.md`, referenciar apenas a cláusula e uma paráfrase curta.

| ID | Fonte | Requisito (paráfrase) | Onde é atendido |
|---|---|---|---|
| ISO-01 | 19650-2 §5.1.7 a/b; PR 1015 §5.2 | Cada contêiner tem um ID único (nome do arquivo) formado por campos separados por delimitador. Cada campo usa uma lista de códigos acordada e documentada. | Etapa 5.2 (convenção de nomenclatura) |
| ISO-02 | 19650-2 §5.1.7 c; 19650-1 §12.1; PR 1015 §5.2 | Atributos do contêiner: estado/adequação, revisão e classificação (NBR ISO 12006-2 / NBR 15965). | Etapa 5.1 (metadados) |
| ISO-03 | 19650-2 §5.1.7 d/e | O contêiner transita entre estados. Cada transição registra o usuário e a data. | Etapas 5.3 e 5.4 (máquina de estados + histórico imutável) |
| ISO-04 | 19650-2 §5.1.7 f; 19650-5 | Acesso controlado no nível do contêiner. | Fase 1 (shares nativos + máscara) e etapa 5.4 |
| ISO-05 | 19650-1 §12.2; 19650-4 §5.4.4 | O conteúdo **Em andamento** não fica visível a outras equipes de tarefa. Só o provedor modifica o WIP. | Etapa 1.4 (WIP fora da árvore compartilhada) |
| ISO-06 | 19650-1 §12.4 | **Compartilhado** é visível a quem tem permissão e não é editável. Para editar, volta ao WIP e é reemitido. | Etapas 1.4 e 5.3 |
| ISO-07 | 19650-1 §12.3; 19650-2 §5.6.3–5.6.4; 19650-4 §6.1 | **Decisão A**: verificação de QA (conformidade) e depois revisão/aprovação pela própria equipe antes de compartilhar. Uma rejeição registra o motivo e as alterações requeridas. | Etapa 5.3 |
| ISO-08 | 19650-1 §12.5; 19650-2 §5.7.1–5.7.4; 19650-4 §6.2 | **Decisão B**: autorização pela parte fornecedora líder e depois aceitação pela parte requerente. Recomenda-se decidir o conjunto (pacote) inteiro, não itens isolados. | Etapa 5.5 (pacotes de entrega) |
| ISO-09 | 19650-1 §12.7; PR 1015 §6.2 | **Arquivado** guarda o histórico completo e permite auditoria. Qualquer contêiner pode ser arquivado. Arquivado é somente leitura. | Etapas 5.3 e 5.6 |
| ISO-10 | PR 1015 Tab. 1 | Códigos de estado: **E** Em andamento, **C** Compartilhado, **P** Publicado, **A** Arquivado (com descrição de uso e valor contratual). No app, letras e nomes seguem o idioma da interface (en: W/S/P/A); a PR 1015 define a forma pt_BR. | Etapa 5.1 |
| ISO-11 | PR 1015 §6.1, §6.3 (Fig. 7) | Revisão = letra do estado (no idioma da interface) + 2 dígitos (pt C01/P01; en S01/P01). Versão de WIP = revisão-alvo + `.NN` (C01.01, C01.02…). Revisão e versão **não** entram no nome do arquivo; o nome permanece estável. | Etapa 5.1 |
| ISO-12 | 19650-4 §5.4; PR 1015 §4.2 | Apontamentos e riscos identificados na revisão são documentados e alocados (pode ser via BCF). | Fase 3 + ligação na etapa 5.3 |
| ISO-13 | 19650-4 §7 | Critérios de revisão: CDE (nome e metadados), conformidade (esquema/formato), continuidade, comunicação (tamanho e checksum), consistência e completude. | Etapa 5.7 (checklist + verificações automáticas) |
| ISO-14 | 19650-2 §5.4.4–5.4.5 | TIDP/MIDP: plano de entregas por equipe e consolidado, com datas-marco. | Etapa 5.8 |
| ISO-15 | PR 1015 §7 | Troca de metadados entre CDEs, manual (CSV/XLSX) ou automatizada (API). | Etapa 5.9 (manual por arquivo; a via automatizada por API fica adiada) |
| ISO-16 | 19650-5 §9.2.8 e outros | Revogar acessos ao fim da participação, trilha de auditoria e projeto sensível. | Etapas 1.9, 5.10 e 5.11 |
| ISO-17 | PR 1015 Tab. 2 | Funcionalidades desejáveis: pastas e permissões, usuários/funções/empresas, notificações, viewer IFC com navegação, cortes, medidas, propriedades e federação, viewer de PDF/imagem, BCF import/export, histórico, relatórios, acesso móvel, APIs. | Fases 1–6 |

### 0.3 Decisões de arquitetura (já tomadas — o agente não altera)
- **D1. Plataforma:**
  - Nextcloud **35** (`min-version=35`, `max-version=35`); PHP **8.3–8.5** (exigência do NC 35, verificada em `lib/versioncheck.php`; o NC 35 já marca o 8.3 como obsoleto, então a recomendação de produção é **8.4**). A VM de dev tem 8.3.6;
  - app PHP clássico com Vue 3 + `@nextcloud/vue` 9 + Vite (`@nextcloud/vite-config`);
  - ID do app: **`bimcde`**, namespace `OCA\BimCde`. O ID é provisório; confirmar com o usuário antes da etapa 0.5, porque não muda depois de publicado.
- **D2. Sem Group Folders.** Os arquivos ficam no storage normal de uma **conta de serviço** (`cde`). Versões e lixeira continuam nativas.
- **D3. Permissões em duas camadas:**
  - **Camada 1 (nativa, sem API privada):** o app cria a estrutura física e os **compartilhamentos nativos** do Nextcloud para grupos que ele mesmo gerencia (§1.4). Isso cobre o ISO-05/06 e o exemplo do usuário ("o elétrico vê tudo e edita só a pasta dele").
  - **Camada 2 (máscara no storage, opcional por obra):** um wrapper de storage que **só retira** permissões dentro de um compartilhamento. Serve para obras legadas (a estrutura atual) e para regras finas. Ela só entra em produção se o spike da etapa 0.9 for aprovado (ADR-001).
- **D4. Transições de estado feitas pelo app** como a conta de serviço: copiar e mover entre áreas, com auditoria própria. Usuários comuns **nunca** têm escrita em Compartilhado, Publicado ou Arquivado.
- **D5. Sem API externa.** As rotas do app servem **apenas à própria interface**, com sessão do Nextcloud + CSRF; o app não implementa OAuth, Bearer nem CORS, não tem rota pública e não documenta nem suporta uso externo. (Como em qualquer rota do Nextcloud, o núcleo também aceita a senha de aplicativo do usuário e dispensa o CSRF quando a requisição traz `OCS-APIRequest: true`; a autorização por obra vale igual e `docs/security.md` descreve o alcance.)
  - O JSON interno de apontamentos **imita a estrutura da BCF-API 3.0** (nomes de campos, viewpoints). Isso facilita import/export `.bcfzip` e deixa aberta uma futura v2 com API, sem compromisso agora.
  - As specs Foundation e Documents API orientam os conceitos: documento com ID estável, versões e metadados, seleção e upload de documentos como fluxo de UI interno.
- **D6. O visualizador abre em página própria do app** (`/apps/bimcde/viewer/...`), não no modal do app Viewer, para controlar CSP, WASM e workers.
- **D7. i18n:** toda string visível passa por `$l->t()` (PHP) ou `t('bimcde', ...)` / `n(...)` (JS), sempre com string literal. Os nomes de pasta da estrutura são **dados** (template por obra, padrão pt-BR) e não mudam com o idioma do usuário.
- **D8. Licença AGPL-3.0-or-later.** É compatível com That Open (MIT), web-ifc (MPL-2.0) e pdf.js (Apache-2.0).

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

### 0.8 Mapa de fases
| Fase | Entrega | Marco | Modelo por etapa |
|---|---|---|---|
| 0 | Ambiente, repositório, scaffold, qualidade, i18n, CI, spike da máscara | App "olá" instalável + ADR-001 | 0.1 N1 · 0.2 N2 · 0.3 N1 · 0.4 **N3** · 0.5 N2 · 0.6 N1 · 0.7 N2 · 0.8 N2 · 0.9 **N3** |
| 1 | Obras, equipes, papéis, estrutura ISO, shares nativos, máscara (se aprovada), importação do legado, trava da conta dona | **v0.1-alpha** | 1.1 N2 · 1.2 N2→N3 · 1.3 **N3** · 1.4 N2 (migrate-legacy N3) · 1.5 N2 · 1.6 **N3** · 1.7 N2 · 1.8 N2 · 1.9 N2→N3 · 1.10 **N3** |
| 2 | Visualizador IFC (federado) e PDF | v0.2 | 2.1 N2 · 2.2 N2→N3 · 2.3 N2 · 2.4 N2 · 2.5 N1 |
| 3 | Apontamentos BCF (3D e 2D), import/export `.bcfzip` | v0.3 | 3.1 N2 · 3.2 N2→N3 · 3.3 N2 · 3.4 N2→N3 · 3.5 N2 · 3.6 N2 · 3.7 **N3** |
| 4 | Notificações, Activity, e-mail, Dashboard, prazos | v0.4 | 4.1 N1 · 4.2 N2 · 4.3 N2 · 4.4 N2 |
| 5 | Fluxo ISO 19650 completo (metadados, nomenclatura, decisões A/B, pacotes, arquivamento, MIDP, auditoria, integridade) | **v0.5-beta** | 5.1 N2 · 5.2 N2 · 5.3 **N3** · 5.4 N2 · 5.5 **N3** · 5.6 N2→N3 · 5.7 N2 · 5.8 N2 · 5.9 N2 · 5.10 N3 · 5.11 N2→N3 |
| 6 | **Adiada.** API externa OpenCDE: não implementar na v1, só referência | — | — |
| 7 | Endurecimento, documentação final e publicação na App Store | **v1.0** | 7.1 N2 · 7.2 **N3** · 7.3 N2 · 7.4 N1→N2 · 7.5 N2 |

Documentação de apoio (test-reports, PROGRESS, CHANGELOG) pode ser sempre delegada a N1.

---

## FASE 0 — Ambiente e fundação

### Etapa 0.1 — Repositório remoto e persistência
- **Objetivo:** garantir que nenhum trabalho se perca. O container é efêmero e é reciclado quando fica ocioso.
- **Pré-requisito:** feito. O repositório `hasgbr/nextcloud-bim-cde` (será **público**) está clonado em `/home/user/nextcloud-bim-cde` (só `README.md`). O app é servido via symlink `custom_apps/bimcde → /home/user/nextcloud-bim-cde`, porque o nome da pasta no NC precisa ser igual ao ID do app. Identidade git: usar o *noreply* já presente no commit inicial (`git log -1 --format=%ae`) com `user.name` = o login do GitHub. Nada além disso.
- **Tarefas:**
  0. Configurar a identidade git anônima e instalar os hooks de privacidade (§0.5). O agente principal (N3) cria `~/.config/bimcde/forbidden.txt` **fora do repositório**.
  1. Trabalhar no clone existente (`/home/user/nextcloud-bim-cde`, branch `main`). Para pushes: `git -c push.negotiate=true push -u origin <branch>` (o clone é raso).
  2. Criar `.gitignore` com `node_modules/`, `vendor/`, `js/`, `css/` (build), `.nc-dev-credentials`, `*.pdf` em `docs/normas/`, `tests/fixtures/large/` e `playwright-report/`.
  3. Criar `LICENSE` (AGPL-3.0-or-later), `README.md` (stub), `AGENTS.md` (copiar os §§0.4–0.7 e o §R deste plano), `CLAUDE.md` (apontando para `AGENTS.md`), `PROGRESS.md` (checklist de todas as etapas deste plano), `LESSONS.md` (pré-populado com o §L abaixo) e `CHANGELOG.md`.
  4. Criar `docs/` com `architecture.md`, `iso-requirements.md` (tabela §0.2, só paráfrases), `adr/`, `research/`, `test-reports/`, `user-guide/{pt_BR,en}/`, `admin-guide/{pt_BR,en}/` e `dev-setup.md`.
- **Testes:**
  - `git push -u origin main` → sucesso;
  - commit de teste contendo um termo da lista proibida → o hook **bloqueia**;
  - commit com uma chave AWS falsa → o gitleaks bloqueia;
  - `git log --format='%ae'` mostra só o noreply.
- **Aceite:** o repositório remoto contém o esqueleto de documentação, e os hooks e o job de CI de privacidade estão ativos.
- **Docs:** `README.md` (o que é o projeto e o status) e `docs/dev-setup.md` (stub).

### Etapa 0.2 — Instância Nextcloud 35.0.3 na VM (instalação nativa)
O Docker está instalado, mas o daemon não roda neste container; por isso a instalação é **nativa**.

Ambiente verificado na VM: Ubuntu 24.04, PHP 8.3.6, PostgreSQL 16, Redis, Node 22, Composer, 4 vCPU, 15 GB de RAM.

- **Tarefas — criar `dev/setup-nextcloud.sh`** (idempotente; roda como root; `set -euo pipefail`):
  1. Pacotes:
     ```
     apt-get update
     apt-get install -y apache2 libapache2-mod-php8.3 php8.3-gmp php8.3-bcmath php8.3-apcu php-imagick php8.3-pgsql php8.3-intl php8.3-zip php8.3-gd php8.3-curl php8.3-mbstring php8.3-xml bzip2 jq nextcloud-desktop-cmd
     ```
     Se um pacote não existir, registrar em LESSONS e seguir sem ele (`imagick` é opcional).
  2. Serviços sem systemd:
     - `pg_ctlcluster 16 main start`
     - `redis-server --daemonize yes`
  3. Banco: usuário `nextcloud`, senha aleatória e banco `nextcloud`. Credenciais em `/home/user/.nc-dev-credentials` (fora do git, `chmod 600`).
  4. Download e verificação:
     - baixar `https://download.nextcloud.com/server/releases/nextcloud-35.0.3.tar.bz2`, mais `.sha256` e `.asc`;
     - `sha256sum -c`;
     - extrair em `/var/www/nextcloud`; diretório de dados em `/var/www/nc-data`;
     - `chown -R www-data:www-data` nos dois.
  5. Instalação:
     ```
     runuser -u www-data -- php /var/www/nextcloud/occ maintenance:install --database pgsql --database-name nextcloud --database-user nextcloud --database-pass "$DBPASS" --admin-user admin --admin-pass "$ADMINPASS" --data-dir /var/www/nc-data
     ```
  6. Configuração via `occ config:system:set`:
     - `trusted_domains 0=localhost`, `1=127.0.0.1`
     - `overwrite.cli.url=http://localhost:8080`
     - `debug=true` (boolean)
     - `loglevel=0`
     - `memcache.local=\OC\Memcache\APCu`
     - `memcache.locking=\OC\Memcache\Redis` e `redis host=localhost port=6379`
     - `apps_paths`: `0` = `/var/www/nextcloud/apps` (url `/apps`, writable false); `1` = `/var/www/nextcloud/custom_apps` (url `/custom_apps`, writable true)
     - `mail_smtpmode=smtp`, `mail_smtphost=127.0.0.1`, `mail_smtpport=1025`, `mail_from_address=nextcloud`, `mail_domain=localhost`
  7. Apache:
     - vhost na porta 8080 com DocumentRoot `/var/www/nextcloud` e `<Directory>` com `AllowOverride All`, `Options FollowSymLinks MultiViews`;
     - `a2enmod rewrite headers env dir mime`;
     - `Listen 8080`;
     - `apachectl start`.
  8. Cron: `occ background:cron` e o script `dev/cron-loop.sh` (`while true; do runuser -u www-data -- php -f /var/www/nextcloud/cron.php; sleep 300; done`), iniciado com `nohup`.
  9. Mailpit para capturar e-mails de teste:
     - baixar o binário de `github.com/axllent/mailpit/releases` para `/usr/local/bin`;
     - `nohup mailpit --smtp 127.0.0.1:1025 --listen 127.0.0.1:8025 &`.
  10. App em desenvolvimento:
      - `chmod o+rx /home/user /home/user/nextcloud-bim-cde`;
      - `ln -s /home/user/nextcloud-bim-cde /var/www/nextcloud/custom_apps/bimcde`.
- **Criar também:**
  - `dev/start.sh`: sobe Postgres, Redis, Apache, cron-loop e Mailpit; serve para quando o container reinicia mas o disco persiste.
  - `dev/occ`: wrapper `runuser -u www-data -- php /var/www/nextcloud/occ "$@"`.
  - `dev/reset.sh`: apaga o banco e os dados e reinstala; pede `--yes`.
  - `dev/logs.sh`: `tail -f /var/www/nc-data/nextcloud.log | jq -c '{time,level,app,message}'`.
- **Testes:**
  - `curl -s http://localhost:8080/status.php | jq .` → `"installed":true` e `"versionstring":"35.0.3"`.
  - `dev/occ status` → `installed: true`.
  - `dev/occ setupchecks` → anotar os avisos em `docs/test-reports/0.2.md`. Avisos de HTTPS e de e-mail são aceitáveis.
  - `curl -u admin:$ADMINPASS -X PROPFIND http://localhost:8080/remote.php/dav/files/admin/ -H 'Depth: 1'` → HTTP 207.
  - `dev/occ background:job:list | head` executa sem erro.
- **Aceite:**
  - o script roda **duas vezes seguidas** sem erro (idempotência);
  - os testes acima passam.
- **Docs:** `docs/dev-setup.md` com os comandos acima, as portas (8080 NC, 8025 Mailpit), onde ficam as credenciais e o que fazer quando o container é reciclado (rodar `dev/setup-nextcloud.sh` de novo).
- **Observação:** depois de validado, propor ao usuário salvar este script como *setup script* do ambiente cloud. Isso é uma ação do agente principal, não do executor.

### Etapa 0.3 — Dados de exemplo (seed)
- **Tarefas — `dev/seed.sh`** (idempotente, usa `dev/occ` e WebDAV):
  1. Usuários com senha padrão de dev salva em `.nc-dev-credentials`:
     - `cde` (conta de serviço);
     - `gestor1` (Administrador CDE);
     - `contratante1` (parte requerente);
     - `coord1` (parte fornecedora líder);
     - `arq_lider`, `arq1`, `est_lider`, `est1`, `ele_lider`, `ele1`, `hid1`;
     - `leitor1` (obra);
     - `externo1` (sem obra).
     Todos com e-mail `<user>@example.test` e idioma (`occ user:setting <u> core lang`): metade `pt_BR`, metade `en`.
  2. Fixtures em `tests/fixtures/`:
     - 2–3 IFCs pequenos (< 5 MB) com licença permissiva. Fontes: repositório `buildingSMART/Sample-Test-Files` (verificar a licença no README) ou os exemplos IFC de `ThatOpen/engine_components` (MIT). Registrar origem e licença em `tests/fixtures/SOURCES.md`.
     - Um PDF de prancha gerado localmente (ex.: com `python3 -c` + reportlab, ou um PDF simples feito por script) para evitar problemas de licença.
     - IFCs grandes (> 50 MB) só via download em `tests/fixtures/large/`, que fica no `.gitignore`.
  3. Estrutura **legada** de exemplo na conta `cde`, imitando a do usuário: `Obras/Obra Legada/{ARQ,EST,ELE,HID}/...` com arquivos dentro. Compartilhar `Obras/Obra Legada` com o grupo `legado-todos`, com edição.
- **Testes:**
  - `dev/occ user:list` lista os 14 usuários;
  - PROPFIND como `ele1` em `/Obra Legada/ARQ/` → 207 e os arquivos são listados.
- **Aceite:** seed idempotente; fixtures com licença documentada.
- **Docs:** seção "Dados de teste" em `docs/dev-setup.md`.

### Etapa 0.4 — Pesquisa obrigatória de base (documentar, sem codar)
Produzir `docs/research/*.md` com caminhos de arquivo e assinaturas reais, lidos de `/var/www/nextcloud` (NC 35.0.3) e de `node_modules`:

1. **`nc35-storage-wrappers.md`** — já verificado: o NC 35 tem o evento **público** `OCP\Files\Events\BeforeFileSystemSetupEvent::addStorageWrapper($name, callable, $priority 0–100)`, usado pelo `files_trashbin`. Usar esse registro (API pública) em vez do hook legado `preSetup`. A classe base `OC\Files\Storage\Wrapper\Wrapper` continua privada; documentar isso. O NC 35 também traz uma nova camada de compartilhamento (`lib/private/Sharing/SharingManager.php`, `core/Sharing/Recipient/*`): investigar se ela muda a forma de criar shares (impacta 1.3).
   - como apps registram wrappers no NC 35: procurar `addStorageWrapper` em `lib/` e `apps/` (ex.: `apps/files_trashbin`, `apps/files_sharing`) e em apps da loja (`files_accesscontrol` e `groupfolders`, pegar o código da branch `stable35` no GitHub);
   - registrar a assinatura do callback, como a prioridade funciona e se existe um evento OCP equivalente (procurar `BeforeFileSystemSetupEvent` / `preSetup`);
   - registrar a ordem relativa ao wrapper da lixeira.
2. **`nc35-sharing.md`:**
   - API `OCP\Share\IManager` para criar share de grupo com permissões (`newShare`, `setNode`, `setShareType(IShare::TYPE_GROUP)`, `setSharedWith`, `setPermissions`, `setSharedBy`, `setShareOwner`, `createShare`);
   - como definir o alvo (nome da montagem);
   - eventos de share;
   - constantes `OCP\Constants::PERMISSION_*`.
3. **`nc35-frontend.md`:**
   - versão de `@nextcloud/files` compatível com o NC 35 e a API para registrar ação de arquivo (`registerFileAction`), aba de sidebar e coluna da lista;
   - como o app Files carrega scripts de apps (`LoadAdditionalScriptsEvent`, `LoadSidebar`);
   - `AddContentSecurityPolicyEvent` e os métodos de `ContentSecurityPolicy` para WASM (`allowEvalWasm` ou equivalente) e `worker-src blob:`.
4. **`nc35-notifications-activity.md`:** `INotifier` (prepare + `IFactory`), `IProvider`/`ISetting` do Activity, Dashboard `IAPIWidgetV2`, `TimedJob` e `IJobList`.
5. **`thatopen.md`** (depois do `npm install` da etapa 0.5):
   - API v3 de `@thatopen/components` 3.6.x e `@thatopen/fragments` 3.6.x: `Components`, `Worlds`, `SimpleScene`, `OrthoPerspectiveCamera`, `FragmentsManager.init(workerUrl)`, `IfcLoader.setup/load`, `Hider`, `Clipper`, `LengthMeasurement`/`AreaMeasurement`, `Viewpoints`, `BCFTopics`, `IDSSpecifications`, `Highlighter` (components-front);
   - exportação e importação de fragments (`model.getBuffer` ou equivalente);
   - obtenção de GlobalId por item.
   - Fontes: `node_modules/@thatopen/*/dist/*.d.ts` e `docs.thatopen.com`.
6. **`opencde.md` (somente estudo de fluxos):** descrever, com links para os commits lidos, os **fluxos** de BCF-API (release_3_0), foundation-API (release_1_1) e documents-API (release_1_0, `swagger.yaml`):
   - ciclo de vida de tópico, comentário e viewpoint;
   - conceito de documento, versão e metadados;
   - fluxo de seleção e upload de documentos;
   - eventos e histórico.
   Para cada conceito, registrar como ele se reflete no modelo interno (tabelas das fases 3 e 5). Baixar os JSON schemas da BCF-API para `tests/contract/schemas/` **só** para validar que o JSON interno de apontamentos tem formato compatível (verificar a licença e registrar). Nada de endpoints externos.
- **Aceite:** cada arquivo cita caminho e linha ou URL+commit de cada API usada. O revisor (agente principal) aprova antes da etapa 0.5.

### Etapa 0.5 — Scaffold do app
- **Tarefas:**
  1. `appinfo/info.xml`:
     - `id=bimcde`, `name` (en) e `name lang="pt_BR"`, `summary`/`description` bilíngues, `version 0.0.1`, `licence agpl`, `namespace BimCde`;
     - categorias `files`, `organization`;
     - `<dependencies><nextcloud min-version="35" max-version="35"/><php min-version="8.3" max-version="8.5"/></dependencies>`;
     - `<navigations>` com a rota `bimcde.page.index`;
     - seções `<background-jobs>`, `<commands>`, `<repair-steps>` e `<settings>` vazias, preenchidas depois.
  2. `composer.json`:
     - PSR-4 `OCA\\BimCde\\` → `lib/`;
     - require-dev: `nextcloud/ocp` (dev-stable35), `phpunit/phpunit` ^11, `vimeo/psalm`, `nextcloud/coding-standard`, `guzzlehttp/guzzle` (testes de integração);
     - scripts `lint`, `cs:check`, `cs:fix`, `psalm`, `test:unit`, `test:integration`.
  3. `lib/AppInfo/Application.php`: `implements IBootstrap`, com `register()` e `boot()` vazios e a constante `APP_ID='bimcde'`.
  4. `lib/Controller/PageController.php`: `index()` retorna um `TemplateResponse` com `templates/main.php` (um `div#bimcde-app`). Carregar o script com `Util::addScript('bimcde','bimcde-main')`.
  5. Frontend:
     - `package.json`: vue 3, `@nextcloud/vue` ^9, `@nextcloud/l10n`, `@nextcloud/axios`, `@nextcloud/router`, `@nextcloud/initial-state`, `@nextcloud/files` ^4.1.1 (faixas iguais às do servidor 35.0.3, ver `nc35-frontend.md` §1), `@nextcloud/dialogs`, `vue-router`, `pinia`;
     - dev: `@nextcloud/vite-config`, `vite`, `vitest`, `@vue/test-utils`, `eslint` + `@nextcloud/eslint-config`, `@playwright/test`, `typescript`;
     - `vite.config.ts` com `createAppConfig({ main: 'src/main.ts' })`;
     - `src/main.ts` monta `App.vue`, que mostra `t('bimcde', 'Common Data Environment')`.
  6. `img/app.svg` e `img/app-dark.svg` (ícone simples, original).
  7. `Makefile`: alvos `build`, `dev`, `test`, `appstore` (stub).
- **Testes:**
  - `composer install && npm ci && npm run build` → `js/bimcde-main.mjs` existe;
  - `dev/occ app:enable bimcde` → "bimcde enabled";
  - Playwright `tests/e2e/smoke.spec.ts`: login como `arq1` → `/apps/bimcde/` → texto visível; usuário pt_BR vê "Ambiente Comum de Dados";
  - `curl` sem login em `/index.php/apps/bimcde/` → redireciona para o login.
- **Aceite:** o app aparece no menu de apps, em pt_BR e en conforme o usuário.
- **Docs:** `docs/architecture.md`, seção "Estrutura de código".

### Etapa 0.6 — Qualidade e testes
- **Tarefas:**
  - `.php-cs-fixer.dist.php` (`nextcloud/coding-standard`) e `psalm.xml` nível 4, com stubs de `nextcloud/ocp`;
  - `tests/bootstrap.php` (autoload do composer);
  - `tests/Unit/`;
  - `tests/Integration/`: Guzzle contra `http://localhost:8080`, com a classe base `IntegrationTestCase` contendo helpers `dav($user)`, `ocs($user)`, `asUser()`, `propfindPermissions($user,$path)`, `put`, `mkcol`, `move`, `delete`, `copy`;
  - `vitest.config.ts`;
  - `playwright.config.ts` (`baseURL` `http://localhost:8080`, `--trace off`) com fixture de login.
- **Testes:**
  - teste unitário trivial (`ApplicationTest`);
  - teste de integração `StatusTest` (status.php);
  - teste vitest de componente;
  - e2e smoke.
  - Todos verdes.
- **Aceite:** os comandos do DoD global funcionam.

### Etapa 0.7 — Pipeline de i18n
- **Tarefas:**
  1. ~~Baixar o `translationtool.phar`~~ → **substituído pelo ADR-002**: `dev/tools/l10n.py` (Python, sem dependências) faz extract, merge, compile e check.
  2. Scripts npm:
     - `l10n:extract` → `python3 dev/tools/l10n.py extract`, que gera `translationfiles/templates/bimcde.pot`;
     - `l10n:merge` → `python3 dev/tools/l10n.py merge`, que sincroniza `translationfiles/pt_BR/bimcde.po` (en é o idioma-fonte; não precisa de .po);
     - `l10n:compile` → `python3 dev/tools/l10n.py compile`, que gera `l10n/pt_BR.js` e `l10n/pt_BR.json`.
  3. `l10n:check` → `python3 dev/tools/l10n.py check`: falha se algum `msgid` do `.pot` estiver sem `msgstr`, se houver `t(` ou `->t(` com argumento que não é literal, ou se `l10n/` estiver desatualizado.
  4. Glossário em `docs/glossario.md` (en ↔ pt_BR), usado em TODAS as traduções:

     | en | pt_BR |
     |---|---|
     | Information container | Contêiner de informação |
     | Work in progress (letter W) | Em andamento (letra E) |
     | Shared (S) | Compartilhado (C) |
     | Published (P) | Publicado (P) |
     | Archived (A) | Arquivado (A) |
     | Suitability | Adequação |
     | Revision | Revisão |
     | Version | Versão |
     | Task team | Equipe de tarefa |
     | Lead appointed party | Parte fornecedora líder |
     | Appointing party | Parte requerente |
     | Issue | Apontamento |
     | Viewpoint | Ponto de vista |
     | Delivery package | Pacote de entrega |
     | Information delivery plan (MIDP/TIDP) | Plano de entrega de informação (MIDP/TIDP) |
     | Classification | Classificação |
     | Discipline | Disciplina |
     | Project | Obra/Empreendimento (UI: "Obra") |

- **Teste:** remover uma tradução → `npm run l10n:check` falha; restaurar → passa.
- **Aceite:** um usuário pt_BR vê 100% da UI em português; en vê inglês.

### Etapa 0.8 — CI (GitHub Actions)
- **Workflows:**
  - `lint.yml`: php-cs, psalm, eslint, l10n-check;
  - `unit.yml`: phpunit unit e vitest;
  - `integration.yml`: job Ubuntu com serviço postgres. Roda `dev/setup-nextcloud.sh` adaptado (variável `CI=1` pula o Mailpit opcional), depois `dev/seed.sh`, `composer test:integration` e Playwright headless.
- **Aceite:** um PR abre os 3 checks e todos ficam verdes. Ficam como obrigatórios na `main` (instrução ao usuário).

### Etapa 0.9 — SPIKE: máscara de permissões no storage (prova de conceito) → ADR-001
- **Objetivo:** validar no NC 35.0.3 que um wrapper consegue tornar a subpasta `ARQ` de um compartilhamento somente leitura para `ele1`, de forma consistente em web, WebDAV e cliente de sync, sem efeito colateral em versões, lixeira ou dados.
- **Tarefas:** código descartável na branch `spike/mask`.
  1. `lib/Storage/SpikeMaskWrapper.php` estende `OC\Files\Storage\Wrapper\Wrapper` (API privada; ver pesquisa 0.4.1).
     - Regra fixa: para o usuário `ele1`, em mounts `SharedStorage` cujo share tem origem em `cde:/Obras/Obra Legada`, os caminhos fora de `ELE/` ficam `READ` apenas.
     - Sobrescrever: `getPermissions`, `isCreatable`, `isUpdatable`, `isDeletable`, `isSharable`, `getMetaData`, `getCache` (retornar um `CacheWrapper` com `formatCacheEntry` aplicando a máscara em `permissions`), `fopen` (modos w/a/x/c/+), `file_put_contents`, `touch`, `mkdir`, `rmdir`, `unlink`, `rename`, `copy`, `copyFromStorage`, `moveFromStorage`, `writeStream`.
     - Negação → `throw new \OCP\Files\ForbiddenException($l->t('…'), false)`.
  2. Registro via listener de `OCP\Files\Events\BeforeFileSystemSetupEvent` → `addStorageWrapper(SpikeMaskWrapper::class, fn, 0)`: prioridade **0** (mais externa, fora da lixeira=1 e do files_lock=10). Detectar share por `$storage->instanceOfStorage(ISharedStorage::class)`; não depender do 3º argumento do callable. Modelo no core: `OC\Files\Storage\Wrapper\DirPermissionsMask` + `CacheDirPermissionsMask`. Ver `docs/research/nc35-storage-wrappers.md`.
- **Matriz de testes** (`tests/Integration/Spike/MaskMatrixTest.php`, com resultado em `docs/test-reports/0.9.md`):

  | # | Ator/canal | Operação | Esperado |
  |---|---|---|---|
  | 1 | ele1 / WebDAV | PROPFIND `ARQ/` → `oc:permissions` | sem `W`, `C`, `K` nem `D` (só leitura e compartilhamento, conforme máscara) |
  | 2 | ele1 / WebDAV | PUT novo arquivo em `ARQ/` | 403, arquivo não criado |
  | 3 | ele1 / WebDAV | PUT sobrescrevendo `ARQ/x.pdf` | 403, conteúdo original intacto (checksum) |
  | 4 | ele1 / WebDAV | DELETE `ARQ/x.pdf` | 403, arquivo continua no lugar e **não** aparece na lixeira de ninguém |
  | 5 | ele1 / WebDAV | MOVE `ARQ/x.pdf` → `ELE/x.pdf` | 403, nada muda |
  | 6 | ele1 / WebDAV | MOVE `ELE/y.pdf` → `ARQ/y.pdf` | 403, `y.pdf` continua em `ELE` |
  | 7 | ele1 / WebDAV | MKCOL `ARQ/nova` | 403 |
  | 8 | ele1 / WebDAV | PUT, MOVE e DELETE dentro de `ELE/` | 201/204, funciona |
  | 9 | ele1 / WebDAV | upload em chunks (v2: MKCOL `/uploads/…`, PUT dos chunks, MOVE `.file`) para `ARQ/` | negado; nenhum arquivo parcial |
  | 10 | ele1 / OCS | criar share de link de `ARQ/x.pdf` com edição | negado ou rebaixado para leitura |
  | 11 | ele1 / `nextcloudcmd` | sincronizar, editar `ARQ/x.pdf` localmente, sincronizar de novo | servidor inalterado; o cliente registra erro ou restaura, **sem apagar nada no servidor** |
  | 12 | ele1 / web | UI do Files em `ARQ/` | botões de novo/upload/excluir ausentes ou desabilitados |
  | 13 | cde (dono) | qualquer operação em `ARQ/` | permitido (o dono não é mascarado) |
  | 14 | arq1 | PUT em `ARQ/` | permitido (a regra é só para `ele1`) |
  | 15 | ele1 | restaurar uma versão antiga de `ARQ/x.pdf` | negado |
  | 16 | todos | `occ files:scan --all` e `occ files:cleanup` depois dos testes | sem erros; contagem de arquivos igual ao seed |
  | 17 | desempenho | PROPFIND Depth 1 numa pasta com 500 itens, com e sem wrapper (10 execuções, mediana) | overhead ≤ 15% |
  | 18 | ele1 | desabilitar o app (`occ app:disable bimcde`) | permissões voltam às do share; nenhum dado alterado. **Atenção: isso é *fail-open*** (o usuário volta a poder editar `ARQ`). Registrar no ADR. |
  | 19 | cde desativado (`occ user:disable cde`) | ele1 acessa as obras | **descobrir** se os shares de um dono desativado continuam acessíveis. Rodar com o appconfig `files_sharing hide_disabled_user_shares` ausente, `yes` e `no` (padrões inconsistentes no 35.0.3, ver `docs/research/nc35-sharing.md` §4). Define se a conta de serviço pode ficar desativada (anti-login) ou se precisa de outra proteção (etapa 1.9). |
  | 20 | ele1 | `occ files:transfer-ownership`, ou admin excluindo `cde` numa cópia descartável da instância | documentar o impacto: excluir a conta de serviço **apaga todos os dados** de todas as obras. Base para a mitigação R-01. |
  | 21 | arq1 com 2 sessões (web + nextcloudcmd) | editar o mesmo arquivo do WIP ao mesmo tempo | o conflito é tratado pelo NC/cliente (arquivo de conflito); nada se perde |

- **Critério go/no-go:**
  - **GO** se 1–16 e 18 passarem e o 17 ficar ≤ 15%.
  - **NO-GO** se qualquer teste de 2–6, 9 ou 11 mostrar perda ou alteração de dados. Nesse caso a camada 2 é abandonada: obras legadas só podem ser migradas para a estrutura ISO (camada 1), e isso é registrado.
- **Saída:** `docs/adr/ADR-001-mascara-storage.md` com contexto, opções, resultado da matriz, decisão e consequências (incluindo a manutenção a cada versão major do NC). A branch do spike não é mergeada; o código definitivo é feito na etapa 1.6.
- **Escala obrigatória:** o ADR é revisado pelo agente principal e pelo usuário antes da fase 1.

---

## FASE 1 — Obras, equipes, estrutura ISO e permissões

### Modelo de permissões (referência para toda a fase)

**Papéis por obra** (`role` = código fixo, rótulo traduzido):

| Código | Rótulo pt_BR | Parte ISO | Capacidades principais |
|---|---|---|---|
| `admin` | Administrador do CDE | gestor da informação | configura a obra, membros, equipes, nomenclatura e regras |
| `appointing` | Parte requerente (Contratante) | parte requerente | lê C/P/A; aceita ou rejeita pacotes (decisão B, aceitação) |
| `lead` | Parte fornecedora líder (Coordenação) | parte fornecedora líder | lê C/P/A; autoriza ou rejeita pacotes (decisão B, autorização); gerencia apontamentos |
| `team_lead` | Líder da equipe de tarefa | líder de equipe | tudo de `team_member` + decisão A (aprovar para compartilhamento) da **sua** equipe |
| `team_member` | Membro da equipe de tarefa | equipe de tarefa | edita o WIP da sua equipe; lê C/P/A; cria apontamentos |
| `reader` | Leitor | — | lê apenas Publicado |

**Estrutura física na conta `cde`** (os nomes vêm do template, padrão pt-BR):
```
/cde/files/CDE/<CODIGO_OBRA>/
   WIP/<EQUIPE>/                   ← 1 pasta por equipe (fora da árvore "Obra")
   _STAGING/                       ← conteúdo congelado em revisão (NÃO compartilhado)
   RESTRITO/<nome>/                ← opcional: contêineres sensíveis com share próprio e lista de membros explícita (ISO-04 sem máscara)
   Obra/
      00_GESTAO/                   (BEP, EIR, MIDP, atas)
      01_COMPARTILHADO/<EQUIPE>/
      02_PUBLICADO/<EQUIPE>/
      03_ARQUIVADO/<EQUIPE>/<ID>/<REV>/
      04_REFERENCIA/               (recursos compartilhados, templates)
```

**Shares nativos criados pelo app** (grupos gerenciados com prefixo `bimcde-<obraId>-`):

| Origem | Grupo | Permissões | Montagem que o usuário vê |
|---|---|---|---|
| `Obra/` | `bimcde-<id>-membros` (todos menos `reader`) | READ (+SHARE só se a obra permitir) | `<Obra> – CDE` |
| `Obra/02_PUBLICADO` | `bimcde-<id>-leitores` | READ | `<Obra> – Publicado` |
| `WIP/<EQ>` | `bimcde-<id>-eq-<EQ>` | READ\|UPDATE\|CREATE\|DELETE (sem SHARE) | `<Obra> – Em andamento – <EQ>` |
| `Obra/00_GESTAO`, `Obra/04_REFERENCIA` | `bimcde-<id>-gestao` (admin, lead) | READ\|UPDATE\|CREATE\|DELETE | `<Obra> – Gestão`, `<Obra> – Referência` |

Com isso, o eletricista vê toda a obra (C/P/A), edita apenas o WIP da equipe ELE e não vê o WIP das outras equipes, o que atende o ISO-05.

A máscara (camada 2), se aprovada, é usada **apenas** para:
- obras em "modo legado" (estrutura antiga, importadas sem migrar);
- regras finas opcionais dentro do WIP (ex.: subpasta de referência só leitura).

### Etapa 1.1 — Banco de dados (migrations + entidades)
- **Tarefas:** `lib/Migration/Version000100Date20261210000000.php` cria as tabelas (prefixo `bimcde_`, colunas `snake_case`, índices indicados):
  - `projects`: `id` PK, `code` varchar(32) único, `name`, `description`, `status` (active/closed), `mode` (iso/legacy), `owner_uid` (default `cde`), `root_fileid` bigint, `root_path`, `wip_fileid`, `template` json, `settings` json, `created_at`, `created_by`.
  - `teams`: `id`, `project_id` FK, `code` (ex.: ELE), `name`, `organization`, `discipline_code`, `wip_fileid`, `group_id`. Unique (`project_id`, `code`).
  - `members`: `id`, `project_id`, `principal_type` (user/group), `principal_id`, `role`, `team_id` nullable, `added_at`, `added_by`, `ended_at` nullable. Index (`project_id`, `principal_id`).
  - `shares`: `id`, `project_id`, `kind` (root/published/wip/mgmt/ref), `team_id`, `nc_share_id`, `group_id`, `permissions`.
  - `acl_rules` (camada 2): `id`, `project_id`, `role`, `team_id` nullable, `path` (relativo, sem barra inicial/final), `permissions` smallint, `created_*`.
  - `audit`: `id`, `project_id`, `actor_uid`, `action`, `object_type`, `object_id`, `data` json, `created_at`. **Somente inserção.**
- Entidades e mappers com `OCP\AppFramework\Db\Entity` / `QBMapper`: `lib/Db/{Project,Team,Member,ProjectShare,AclRule,AuditEntry}.php` + `*Mapper.php`.
- **Testes:**
  - `dev/occ app:disable bimcde && dev/occ app:enable bimcde` → as tabelas existem (`psql \dt oc_bimcde_*`);
  - `dev/occ migrations:status bimcde` executa sem erro;
  - testes unitários dos mappers com DB mockado são opcionais; o principal é o teste de integração da etapa 1.3.
- **Aceite:**
  - migration reexecutável;
  - nomes ≤ 27 caracteres (limite do Oracle; regra do NC);
  - colunas JSON como `Types::JSON`.
- **Lição pré-registrada:** a classe de migration nunca é alterada depois de mergeada; sempre se cria uma nova.

### Etapa 1.2 — Serviços de domínio (PHP puro, testáveis)
- **Tarefas:**
  - `lib/Service/ProjectAccessService.php`: `getRoles(uid, projectId): Role[]` (considera membros diretos e grupos via `IGroupManager`), `assertRole(uid, projectId, Role...)`, `isMember`, `teamsOf(uid, projectId)`.
  - `lib/Service/PathRuleResolver.php` (camada 2, **sem dependência do NC**). Algoritmo:
    1. normalizar o caminho (remover `./`, barras duplas; rejeitar `..`);
    2. para cada papel ou equipe do usuário, achar a regra de prefixo mais longo (`path === rule` ou `str_starts_with(path, rule.'/')`; regra `''` é a raiz);
    3. o resultado é o OR bit a bit dos papéis;
    4. sem regra, o padrão é `READ`;
    5. aplicar travas: pastas estruturais (lista vinda do template) perdem DELETE e rename.
  - `lib/Model/Permission.php`: constantes iguais a `OCP\Constants` e helpers `has()`, `toDav()`.
  - `lib/Service/AuditService.php`: `log(projectId, actor, action, objectType, objectId, data)`.
- **Testes unitários** (`tests/Unit/Service/PathRuleResolverTest.php`) — no mínimo 25 casos com data provider:
  - raiz;
  - prefixo parecido (`ELE` vs `ELE2`);
  - aninhamento profundo;
  - união de dois papéis;
  - caminho com acentos e espaços;
  - `..` lança exceção;
  - pasta estrutural sem DELETE;
  - regra vazia.
- **Aceite:** cobertura ≥ 90% nessas classes (`phpunit --coverage-text`).

### Etapa 1.3 — Criação de obra (camada 1)
- **Tarefas:** `lib/Service/ProjectService::create(code, name, template, creatorUid)`.
  1. Valida `code` (regex `^[A-Z0-9-]{2,16}$`).
  2. Garante que a conta de serviço existe (configurável em `IAppConfig` `service_account`, padrão `cde`).
  3. Cria as pastas via `IRootFolder->getUserFolder('cde')`, conforme o template `lib/Resources/templates/iso-ptbr.json`:
     ```json
     {"wip":"WIP","root":"Obra","areas":{"mgmt":"00_GESTAO","shared":"01_COMPARTILHADO","published":"02_PUBLICADO","archived":"03_ARQUIVADO","reference":"04_REFERENCIA"},"teams":[{"code":"ARQ","name":"Arquitetura"},{"code":"EST","name":"Estrutura"},{"code":"ELE","name":"Elétrica"},{"code":"HID","name":"Hidrossanitário"}]}
     ```
     Criar também o template `iso-en.json` em inglês.
  4. Cria os grupos (`IGroupManager->createGroup`) com display name legível (`Obra X – Membros`).
  5. Cria os shares da tabela de shares acima via `IShareManager`. O `sharedBy` e o `owner` são `cde`.
  6. Grava `projects`, `teams` e `shares`.
  7. Registra a auditoria.
  - ~~Tudo dentro de `IDBConnection->beginTransaction()`~~ → **compensação explícita** em vez de transação de banco (ADR-003): em caso de falha, cada efeito é desfeito em ordem inversa (shares, grupos, linhas; as pastas só são apagadas se estiverem vazias) e o erro é relançado. A conta de serviço entra em todos os grupos gerenciados, e as montagens são recolocadas com `moveShare` quando alguém entra num grupo (ADR-003).
  - `addMember(projectId, principal, role, teamId?)`: adiciona aos grupos certos conforme o papel (membros → `membros`; reader → `leitores`; team_* → `eq-<EQ>`; admin/lead → `gestao`). `removeMember` / `endParticipation` remove dos grupos, grava `ended_at` e audita.
  - Os grupos `bimcde-*` são **gerenciados**: um listener em `UserAddedEvent`/`UserRemovedEvent` registra na auditoria alterações feitas fora do app; o `occ bimcde:repair` reconcilia.
  - **Pontos de montagem organizados (R-07):** ao adicionar um membro, mover o alvo do share recebido para `/CDE/<CÓDIGO> – <área>` na home do usuário. Mecanismo (pesquisa 0.4, `nc35-sharing.md` §3): criar o share com target `/CDE/<CÓDIGO> – <área>` e ouvir `OCP\Share\Events\VerifyMountPointEvent` → `setParent('/CDE')` + `setCreateParent(true)` para shares gerenciados; `IShareManager::moveShare($share, $uid)` fica para o repair. Testar também com `shareapi_only_share_with_group_members=yes` (o sharer `cde` não é membro dos grupos). Assim o usuário vê uma única pasta `CDE/` na raiz, e os caminhos ficam iguais entre colegas, o que preserva referências relativas (xrefs, links IFC). `bimcde:repair` detecta alvos renomeados pelo usuário e avisa sem forçar.
  - **Grupos neutros (R-10):** o ID do grupo é `bimcde-<id numérico>-<sufixo>`. O display name contém só o **código** da obra, não o nome, para não vazar nomes de obras no autocompletar de compartilhamento. O guia do admin recomenda restringir o autocompletar a membros do mesmo grupo (`shareapi_only_share_with_group_members`).
- **Testes de integração** (`tests/Integration/ProjectCreationTest.php`):
  - criar a obra `OBR1` com o template pt;
  - adicionar `ele_lider` (team_lead ELE), `ele1` (team_member ELE), `arq1` (team_member ARQ), `coord1` (lead), `contratante1` (appointing), `leitor1` (reader);
  - matriz via WebDAV:

    | Usuário | Ação | Esperado |
    |---|---|---|
    | ele1 | PROPFIND na raiz do usuário | vê `OBR1 – CDE` e `OBR1 – Em andamento – ELE`; **não** vê WIP ARQ |
    | ele1 | PUT em `WIP ELE` | 201 |
    | ele1 | PUT em `OBR1 – CDE/01_COMPARTILHADO/ELE/` | 403 |
    | ele1 | PUT em `WIP ARQ` | inacessível (404) |
    | leitor1 | acesso | só vê `OBR1 – Publicado` |
    | externo1 | acesso | não vê nada |
    | coord1 | escrita em `00_GESTAO` | 201 |

  - com `nextcloudcmd` como `ele1`: a sincronização baixa CDE + WIP ELE; editar um arquivo em `01_COMPARTILHADO` localmente e sincronizar → o servidor fica inalterado.
- **Aceite:** matriz 100% verde; criar a mesma obra duas vezes dá erro limpo sem lixo (verificar grupos, shares e pastas).

### Etapa 1.4 — Comandos `occ`
- **Comandos** em `lib/Command/` e `info.xml`:
  - `bimcde:project:create <code> <name> [--template=iso-ptbr]`
  - `bimcde:project:list` (tabela)
  - `bimcde:member:add <code> <user|group:gid> <role> [--team=ELE]`
  - `bimcde:member:remove …`
  - `bimcde:team:add <code> <TEAM> <name>`
  - `bimcde:access:check <user> <code> <path>`: imprime os papéis e as permissões efetivas, com explicação de qual share ou regra decidiu
  - `bimcde:repair [<code>] [--dry-run]`: reconcilia grupos, shares e pastas com o banco
  - `bimcde:project:import-legacy <ownerUid> <path> <code> [--map ARQ=ARQ,ELE=ELE…] [--dry-run]`: registra uma obra **legada** (mode=legacy), **sem mover arquivos**
  - `bimcde:project:migrate-legacy <code> --dry-run|--execute`: **copia** (nunca move) os arquivos do legado para a estrutura ISO (`Obra/01_COMPARTILHADO/<EQ>/`, estado C, revisão C01) e gera um relatório CSV. O original fica intacto.
  - > **Implementado (ADR-004):** `migrate-legacy <legado> <obra ISO> [--execute] [--report=csv]`. O destino é uma obra ISO já criada com as mesmas equipes; sem `--execute` é simulação. Estado e revisão ficam no CSV, em forma neutra (`shared`, `1`), até a tabela de contêineres (5.1). `import-legacy` grava as regras por equipe em `acl_rules` (efeito com a máscara, 1.6) e não cria grupos nem shares.
- **Testes:**
  - integração de cada comando (o `dev/occ` com saída esperada);
  - `migrate-legacy --execute` na "Obra Legada" do seed: contagem e checksums SHA-256 iguais entre origem e destino (script `dev/tools/compare-trees.py`).
- **Aceite:** todos os comandos com `--help` bilíngue, códigos de saída 0/1 corretos e `--dry-run` sem efeitos (verificado comparando o banco e os arquivos antes e depois).

### Etapa 1.5 — API REST (OCS) de obras e membros
- **Rotas** (`appinfo/routes.php`, `ocs`), prefixo `/ocs/v2.php/apps/bimcde/api/v1`:
  - `GET /projects` (somente as do usuário)
  - `POST /projects` (admin NC ou grupo autorizado em `IAppConfig` `project_creators`)
  - `GET /projects/{id}`
  - `PATCH /projects/{id}`
  - `GET|POST /projects/{id}/members`
  - `DELETE /projects/{id}/members/{memberId}`
  - `GET|POST /projects/{id}/teams`
  - `GET /projects/{id}/access?path=` (simulador)
  - `GET /projects/{id}/audit?limit&offset` (admin)
- **Regras:** cada controller chama `ProjectAccessService` primeiro; erros em JSON `{message}` traduzido; DTOs em `lib/Dto/`. Gerar OpenAPI com `nextcloud/openapi-extractor` (dev) em `openapi.json`.
- **Testes:**
  - `tests/Integration/Api/ProjectsApiTest.php`: autorização (401 sem login; 403 para não membro; 403 se `team_member` tenta adicionar membro), validação (400) e fluxo feliz;
  - `openapi.json` gerado sem erros.
- **Aceite:** nenhum endpoint vaza dados de obra para não membros (teste específico com `externo1` em todas as rotas).

### Etapa 1.6 — Máscara de storage definitiva (aprovada: ADR-001 aceito em 2026-12-04, restrita ao modo legado e a regras finas)
- **Tarefas:**
  - `lib/Storage/PermissionMaskWrapper.php`, `MaskedCache.php` e `ProjectMountResolver.php`.
  - `ProjectMountResolver`:
    - para um `SharedStorage`, obtém o share e o node de origem (dono + caminho interno);
    - decide se está dentro de uma obra `mode=legacy` (ou com `acl_rules` não vazias);
    - calcula o `prefix` relativo à raiz da obra;
    - cache em `ICacheFactory->createDistributed('bimcde-mounts')` com chave `shareId`, invalidado nos eventos de share e de obra.
  - O wrapper usa `PathRuleResolver` e o cache por requisição dos papéis do usuário.
  - UI de regras em `acl_rules` (etapa 1.7) e o comando `bimcde:acl:set <code> <role|team> <path> <perms>`.
  - Achados do spike (ADR-001): manter as permissões exibidas coerentes (pastas estruturais sem UPDATE, para evitar 500 no rename via DAV); no modo legado, retirar SHARE por padrão ou rebaixar/revogar reshares e links quando uma regra endurecer, porque as permissões de reshare são fixadas na criação.
  - Reexecutar a matriz do spike (0.9) **contra a implementação definitiva** e acrescentar:
    - renomear a raiz do share (o caminho da obra muda → as regras continuam válidas);
    - usuário com dois papéis;
    - grupo aninhado;
    - remoção do membro durante a sessão (o cache é invalidado em ≤ 1 requisição).
- **Aceite:** matriz verde; `docs/permissions.md` explica o algoritmo com diagramas e exemplos.
  - > **Implementado (adendo do ADR-001):** máscara só em obras legadas, ligada por `bimcde:project:mask --enable` (o `import-legacy` a deixa desligada); pasta da obra localizada pelo fileid; share de pasta acima da obra mascara a obra e trava as pastas intermediárias; SHARE sempre retirado; obra encerrada só leitura; *fail-closed* quando o cálculo falha. **Desvio:** sem o cache distribuído `bimcde-mounts`: regras e participações são lidas do banco a cada requisição (o APCu do `occ` não invalidaria o do Apache; janelas de cache seriam *fail-open*; custo medido ≤ 4%). Comandos `bimcde:acl:set|list`. "Grupo aninhado" virou "participação por grupo do NC" (o NC não tem grupos aninhados). Regras finas dentro do WIP de obras ISO ficam para quando a UI de regras existir (1.7).
- **Se NO-GO:** pular esta etapa. O modo legado passa a significar "somente leitura para todos, exceto o dono", aplicado por shares nativos, e a migração (1.4) é o caminho recomendado.

### Etapa 1.7 — Interface: obras, equipes, membros, permissões
- **Telas** (Vue, `@nextcloud/vue`: `NcAppNavigation`, `NcAppContent`, `NcListItem`, `NcSelect`, `NcModal`, `NcDialog`, `NcCheckboxRadioSwitch`):
  1. **Lista de obras:** cartões com código, nome, papel do usuário e contadores (placeholder).
  2. **Nova obra** (wizard): dados → template → equipes → membros → revisar → criar. Mostra erros do servidor.
  3. **Obra › Equipes:** CRUD; criar uma equipe gera a pasta WIP, o grupo e o share.
  4. **Obra › Membros:** busca de usuários e grupos (`@nextcloud/vue` `NcSelectUsers` ou a API `core/autocomplete`), papel, equipe, "encerrar participação" (com confirmação e motivo).
  5. **Obra › Permissões:** matriz somente leitura (papel × área) gerada do modelo, mais o **simulador** ("como o usuário X vê o caminho Y" → chama `/access`). Edição de regras finas só no modo legado ou com camada 2.
  6. **Obra › Auditoria:** tabela paginada e exportação CSV.
- **Testes:**
  - vitest dos componentes (render, validação do formulário);
  - Playwright `projects.spec.ts`: `gestor1` cria `OBR2` com 2 equipes e adiciona `ele1`; `ele1` faz login e vê a obra; `ele1` não vê o botão "Membros > adicionar".
  - Acessibilidade: `@axe-core/playwright` sem violações *serious/critical* nessas telas.
- **Aceite:** fluxo completo sem usar `occ`; UI 100% traduzida nos dois idiomas (screenshots en/pt anexados em `docs/test-reports/1.7.md`).

### Etapa 1.8 — Integração com o app Files
- **Tarefas:**
  - aba de sidebar "CDE" (`registerSidebarTab` do `@nextcloud/files` 4.x: a aba é um **Web Component** com `tagName` `bimcde-files-sidebar-tab`, definido com `defineCustomElement` do Vue no `onInit`; ver `nc35-frontend.md` §3.1) mostrando a obra, a área (WIP/C/P/A/Gestão), a equipe, o papel do usuário e, nas fases futuras, o estado, a revisão e os apontamentos;
  - endpoint `GET /api/v1/files/{fileId}/context` que resolve `fileId` → obra e área, verificando que o usuário enxerga o arquivo.
- **Testes:** e2e: abrir a sidebar de um arquivo em `WIP ELE` → mostra "Em andamento – ELE"; um arquivo fora de obra mostra "Fora de obra CDE".
- **Aceite:** sem erros no console; a aba não aparece para pastas pessoais (ou mostra o estado vazio).

### Etapa 1.9 — Eventos, consistência e segurança da fase
- **Listeners:**
  - `NodeRenamedEvent`/`NodeDeletedEvent` nas pastas estruturais: bloquear quando possível; senão registrar e alertar o admin via notificação na fase 4. No modo ISO isso nunca ocorre, porque só o `cde` tem escrita;
  - `UserDeletedEvent` → encerra a participação;
  - `GroupDeletedEvent` de grupo `bimcde-*` → recriar via repair e auditar.
- **Configuração da obra:**
  - "Obra sensível" (ISO-16): desabilita a criação de links públicos e de shares federados nos caminhos da obra, via listener `BeforeShareCreatedEvent` ou equivalente da pesquisa 0.4.2, que lança `GenericShareException` traduzida;
  - auditoria de downloads é opcional (fase 5).
- **Proteção da conta de serviço (R-01, R-02):**
  - setup check próprio (`OCP\SetupCheck\ISetupCheck`) que alerta, em Administração › Visão geral, quando a conta de serviço:
    - tem login habilitado com senha conhecida;
    - tem app passwords ou 2FA ausente;
    - tem cota ≠ ilimitada;
    - não está excluída do *expire* de lixeira e versões;
    - ou quando `files_versions` ou `files_trashbin` estão desabilitados;
  - listener `BeforeUserDeletedEvent` para a conta de serviço: registra auditoria crítica e envia notificação a todos os admins. Se a pesquisa mostrar que o evento permite abortar, abortar.
  - O guia do admin traz um **aviso em destaque**: nunca excluir nem transferir a conta de serviço; procedimento de backup antes de upgrades.
  - **Proteção (a), decidida no ADR-001 (achado 5):** a conta de serviço fica **ativa**, porque desativá-la esconde as obras (teste 19). Medidas: senha aleatória de 64 caracteres descartada, app passwords bloqueados, `login` bloqueado via listener (o evento que permite abortar vem da pesquisa obrigatória da 1.9) e o setup check alerta se algo disso falhar. **Nunca** usar `occ user:disable` nessa conta.
- **Testes:**
  - integração para cada listener;
  - tentativa de link público numa obra sensível → negado;
  - o setup check acusa a cota limitada da conta de serviço.

### Etapa 1.10 — Trava contra exclusão da conta dona e dos arquivos `[N3]`
**Decisão do usuário:** conta dedicada (`cde`), com proteção contra exclusão acidental.

**Fatos verificados no código do NC 35.0.3** (registrar em `docs/research/nc35-user-deletion.md`):
- Os passos destrutivos rodam em listeners de `BeforeUserDeletedEvent` e `UserDeletedEvent`.
- `OC\User\User::delete()` (`lib/private/User/User.php` ~l.257) dispara `BeforeUserDeletedEvent` **antes** de qualquer alteração.
- O `EventDispatcher` (`lib/private/EventDispatcher/EventDispatcher.php`) **não captura exceções**, e `registerEventListener()` aceita **prioridade**.
- Já no `BeforeUserDeletedEvent`, o `files_trashbin` (`apps/files_trashbin/lib/Listener/EventListener.php`) **apaga a lixeira** do usuário, e o `UserDeletedFilesCleanupListener` prepara a remoção da home.
- Web, OCS (`provisioning_api` `deleteUser`) e `occ user:delete` passam todos por `User::delete()`.

**Tarefas:**
1. **Trava da conta:**
   - `ProtectedAccountListener`, registrado para `BeforeUserDeletedEvent` com **prioridade alta (ex.: 1000)**, para rodar antes da lixeira e da limpeza de arquivos (todos os listeners do core usam 0; ver `nc35-user-deletion.md`). Na OCS, verificar se a mensagem chega à UI; se vier genérica, usar `OCSForbiddenException` quando o contexto for OCS;
   - se o usuário for a conta dona (ou estiver na lista `protected_accounts`), **lança uma exceção** com mensagem traduzida ("Esta conta guarda os arquivos das obras do CDE e está protegida contra exclusão");
   - a exclusão é abortada antes de qualquer efeito, registrada na auditoria, e todos os admins são notificados.
2. **Destrava deliberada (2 etapas):**
   - `occ bimcde:protection:unlock <uid> --reason "…"` gera um código;
   - `occ bimcde:protection:confirm <código>` libera **uma** exclusão nos 10 minutos seguintes;
   - só pelo terminal do servidor, com tudo auditado.
3. **Outros caminhos que não têm evento bloqueante** (detectar e alertar, sem bloquear):
   - `occ files:transfer-ownership` da conta dona: só existe `ShareTransferredEvent` depois do fato. O verificador de integridade (5.11) detecta a ausência dos arquivos, e o guia do admin traz um aviso;
   - apps que excluem usuários inativos automaticamente (ex.: **User retention**, da App Store): o setup check avisa se o app estiver ativo e a conta dona não estiver num grupo excluído. O app cria o grupo `bimcde-protegidos` para isso;
   - backends LDAP/SAML: a conta dona deve ser **local** (o setup check valida o backend).
4. **Proteção dos arquivos:**
   - áreas C/P/A: só a conta dona escreve, e ela não tem login interativo (1.9), então não há exclusão acidental por usuários. Adulterações por fora são detectadas pela integridade (5.11);
   - área WIP: exclusões de membros vão para a lixeira da conta dona;
   - tela **"Lixeira da obra"** para líderes e admin, que lista e restaura itens excluídos do WIP da sua equipe via `OCA\Files_Trashbin\Trash\ITrashManager` como a conta dona. O nome exato da API vai para a pesquisa;
   - setup check exigindo retenção mínima de lixeira e versões (ex.: `trashbin_retention_obligation=30, auto`);
   - **pesquisa + teste:** verificar se um listener de `BeforeNodeDeletedEvent` (disparado em `lib/private/Files/Node/HookConnector.php`) consegue abortar a exclusão de forma limpa via WebDAV e cliente de sync. Se sim, oferecer a opção por obra "impedir exclusão de pastas com mais de N itens no WIP por membros (só líderes)". Se não, registrar no LESSONS e manter só a lixeira.
5. **Backup:** o guia do admin passa a ter um capítulo obrigatório de backup e restauração (banco + dados + `config.php`), com **teste de restauração** documentado. O setup check exibe a data do último `occ bimcde:backup:mark-verified`, registrada manualmente pelo admin após um teste de restauração.

**Testes (instância descartável, `dev/reset.sh` antes e depois):**
- excluir `cde` pela interface de usuários, pela API OCS e por `occ user:delete cde` → as 3 falham com a mensagem traduzida. Depois, verificar que: os arquivos estão intactos (contagem + sha256), a **lixeira da conta continua intacta**, os shares continuam acessíveis a `ele1`, e há auditoria + notificação;
- unlock + confirm → a exclusão é permitida uma vez; uma segunda tentativa sem novo unlock → bloqueada;
- código expirado (forçar o relógio) → bloqueado;
- excluir um arquivo do WIP como `ele1` → `ele_lider` o vê na "Lixeira da obra" e restaura;
- setup check acusa o User retention ativo sem a exclusão do grupo.

**Aceite:** nenhuma forma suportada (UI, API, occ) exclui a conta dona sem a destrava em 2 etapas; o guia documenta as rotas não bloqueáveis (transfer-ownership e acesso direto a disco ou banco).
**Docs:** `docs/admin-guide/*/conta-dona.md` explicando o que a trava cobre e o que **não** cobre.
**A release v0.1-alpha (critério da 1.9) só sai depois desta etapa concluída.**
- **Aceite + release v0.1-alpha:**
  - `make appstore` gera um tarball;
  - instalação limpa numa instância NC 35 recém-resetada (`dev/reset.sh`) funciona;
  - `docs/admin-guide` (pt/en): instalação, conta de serviço, criar obra, importar legado, papéis.

---

## FASE 2 — Visualizadores

### Etapa 2.1 — Página do visualizador, CSP e assets
- **Tarefas:**
  - Rota `GET /apps/bimcde/viewer` (`PageController::viewer`, que aceita `?project=&files=1,2,3`).
  - CSP **por resposta** (pesquisa 0.4, `nc35-frontend.md` §4): no `PageController::viewer()`, `new ContentSecurityPolicy()` → `allowEvalWasm()` + `addAllowedWorkerSrcDomain('blob:')` + `addAllowedWorkerSrcDomain("'self'")` → `$response->setContentSecurityPolicy($csp)`. Não usar o evento global `AddContentSecurityPolicyEvent` (afetaria todas as páginas).
  - Vite:
    - entry `src/viewer.ts`;
    - copiar `web-ifc/*.wasm` e o worker de `@thatopen/fragments` para `js/vendor/` (`vite-plugin-static-copy` ou `rollupOptions`);
    - as URLs são obtidas com `generateFilePath('bimcde','js','vendor/...')`.
  - Dependências: `three` (versão exigida pelo peer de `@thatopen/components` 3.6), `@thatopen/components` 3.6.x, `@thatopen/components-front` 3.6.x, `@thatopen/fragments` 3.6.x, `web-ifc` (a versão que o peer exige), `pdfjs-dist` 6.x.
- **Testes:** e2e: abrir `/apps/bimcde/viewer` vazio → canvas presente e sem erros de CSP no console (capturar `page.on('console')`).
- **Aceite:** zero violações de CSP; o bundle do viewer é carregado só na página do viewer (verificar o tamanho de `bimcde-main` < 300 KB gz).

### Etapa 2.2 — Carga de IFC e cache de fragments
- **Backend:**
  - `GET /api/v1/files/{fileId}/content`: stream do arquivo via `getUserFolder(uid)->getById()`; 404 se o usuário não vê; `Content-Type` correto; suporte a `Range` se simples.
  - `GET /api/v1/files/{fileId}/fragments`: retorna o `.frag` cacheado se existir para o `etag` atual (`IAppData` `fragments/{fileid}-{etag}.frag`); senão 404.
  - `PUT /api/v1/files/{fileId}/fragments?etag=`: o cliente envia o `.frag` gerado. Validar se o usuário tem leitura e se o etag é o atual; limite de tamanho configurável.
  - **Envenenamento de cache (R-12):** um `.frag` enviado por um usuário é exibido a outros. Regras:
    - o cache **compartilhado** só aceita upload de quem tem UPDATE no arquivo de origem (a equipe dona no WIP) ou de membros com papel `lead`/`admin`;
    - os demais gravam em cache **por usuário** (`fragments/{uid}/…`);
    - o cache compartilhado registra quem o gerou;
    - o viewer tem a opção "recarregar a partir do IFC original".
  - Job de limpeza de frags órfãos (`TimedJob` semanal).
- **Frontend** (`src/viewer/engine/IfcEngine.ts`, encapsulando That Open):
  - métodos `init(container)`, `loadFile(fileId, name)` (tenta o frag; senão baixa o IFC, converte com `IfcLoader`, faz upload do frag em background), `unload`, `dispose`;
  - barra de progresso com etapas traduzidas ("Baixando", "Convertendo", "Preparando").
- **Testes:**
  - vitest com mock das APIs (fluxo cache hit/miss);
  - e2e: abrir o IFC do seed → modelo renderizado (verificar que `canvas` não está vazio via `toDataURL` com pixels não uniformes); segunda abertura usa o cache (a request de `/content` não acontece);
  - IFC grande de 50 MB: tempo da primeira e da segunda abertura registrado no test-report (meta: segunda abertura ≤ 30% da primeira).
- **Aceite:** um usuário sem acesso recebe 404 em `/content` e em `/fragments` (teste com `externo1`).

### Etapa 2.3 — Ferramentas do visualizador 3D
- **Funcionalidades** (cada uma num componente Vue e num módulo de engine):
  - navegação (orbitar, pan, zoom, enquadrar tudo, vistas predefinidas, troca perspectiva/ortográfica);
  - árvore espacial (Site › Building › Storey › elementos) com visibilidade;
  - seleção com painel de propriedades (Psets);
  - ocultar, isolar e mostrar tudo;
  - cortes (planos, caixa de corte);
  - medição de distância, área e volume se disponível;
  - federação: seletor de modelos da obra (lista arquivos `.ifc` das áreas C/P e do WIP visível ao usuário); carregar e descarregar vários modelos.
- **Testes:**
  - e2e por ferramenta (ex.: clicar num elemento → painel mostra o `GlobalId`; criar corte → `clippingPlanes.length === 1`, via hook de teste exposto em `window.__bimcdeTest` apenas em build de dev);
  - teste manual guiado no test-report (checklist com screenshot).
- **Aceite:** checklist PR 1015 Tab. 2 "Gestão de modelos BIM" totalmente atendido.

### Etapa 2.4 — Visualizador PDF e imagens
- **Tarefas:**
  - `src/viewer/pdf/PdfViewer.vue` com `pdfjs-dist`: páginas, miniaturas, zoom, rotação, busca de texto e camada SVG por cima para marcações (usada na fase 3);
  - imagens (JPG/PNG) no mesmo componente, modo imagem;
  - comparação de revisões: dois PDFs sobrepostos com transparência ou diferença de cor (canvas com `globalCompositeOperation='difference'`).
- **Testes:** e2e para abrir o PDF do seed → n páginas corretas; zoom; busca encontra um texto conhecido.
- **Aceite:** o worker do pdf.js é carregado sem violação de CSP.

### Etapa 2.5 — Pontos de entrada
- **Tarefas:**
  - ação de arquivo no Files para `.ifc`, `.pdf`, `.png` e `.jpg` dentro de obras: "Abrir no visualizador BIM", que abre a página do viewer em nova aba;
  - botão "Abrir modelo federado" na página da obra.
- **Aceite:** e2e a partir da lista do Files.

---

## FASE 3 — Apontamentos (BCF)

### Etapa 3.1 — Modelo de dados BCF 3.0
- **Migration nova** com as tabelas:
  - `topics`: `guid` PK char(36), `project_id`, `topic_type`, `topic_status`, `title`, `priority`, `index_no`, `labels` json, `creation_date`, `creation_author`, `modified_date`, `modified_author`, `assigned_to`, `stage`, `description`, `due_date`, `server_assigned_id` (sequencial por obra, ex.: OBR1-0042);
  - `topic_files`: `topic_guid`, `ifc_project`, `filename`, `date`, `reference` (fileid ou URL);
  - `comments`: `guid`, `topic_guid`, `date`, `author`, `comment`, `viewpoint_guid`, `modified_*`;
  - `viewpoints`: `guid`, `topic_guid`, `index_no`, `kind` (3d/pdf), `camera` json, `lines` json, `clipping_planes` json, `components` json (selection/visibility/coloring), `pdf_markup` json (`{fileId, page, rect:{x,y,w,h} normalizado 0–1, shapes:[…], zoom}`), `snapshot_path` (IAppData);
  - `doc_refs`, `related_topics`;
  - `topic_events` (somente inserção): `topic_guid`, `date`, `author`, `type` (`status_updated`, `title_updated`, `label_added`…), `value`. Espelha os *events* da BCF-API §3.9 e alimenta o histórico (3.3) e o Activity (4.3). Acrescentado pela pesquisa 0.4 (`opencde.md` §2.1);
  - `project_extensions`: `project_id`, json com `topic_type`, `topic_status`, `topic_label`, `priority`, `users`, `stage`. Os valores padrão são traduzidos na exibição, mas armazenados como códigos.
- **Padrões:**
  - status: `open`, `in_progress`, `resolved`, `closed` (pt: Aberto, Em andamento, Resolvido, Fechado);
  - tipos: `clash`, `question`, `request`, `comment`, `rfi`;
  - prioridade: `low`, `normal`, `high`, `critical`.
- **Aceite:** migration ok; schema documentado em `docs/bcf-model.md` com o mapeamento para BCF 3.0 XML e JSON.

### Etapa 3.2 — API **interna** de apontamentos (JSON no formato da BCF-API 3.0, só sessão + CSRF, sem acesso externo)
- **Rotas:** `/apps/bimcde/bcf/3.0/projects/{project_id}/...` com `topics`, `comments`, `viewpoints` (+ `/snapshot`, `/selection`, `/coloring`, `/visibility`), `files`, `document_references`, `related_topics`, `extensions`. `project_id` = código da obra.
  - Suporte OData `$filter` (subset: `topic_status`, `assigned_to`, `topic_type`, `labels/any()`, `creation_date gt`), `$orderby` e `$top`/`$skip`.
  - Bloco `authorization` (`topic_actions`, `comment_actions`) quando `includeAuthorization=true`.
- **Autorização:**
  - criar: todos os papéis exceto `reader`;
  - editar o tópico: autor, `lead`, `admin` e o responsável (só o status);
  - excluir: `admin`.
- **Validação:** JSON contra `tests/contract/schemas` (draft-03: usar `justinrainbow/json-schema`, dev) nos testes de contrato.
- **Testes:**
  - `tests/Contract/BcfApiContractTest.php`: para cada endpoint, a resposta valida no schema oficial;
  - `tests/Integration/Bcf/*`: CRUD, permissões e filtros OData (≥ 10 casos);
  - OData malformado → 400.
- **Aceite:** 100% dos schemas de resposta válidos; nenhuma rota acessível a não membro.

### Etapa 3.3 — UI de apontamentos
- **Telas:**
  - lista (tabela com filtros e busca) e quadro kanban por status;
  - detalhe: título, descrição, tipo, status, prioridade, responsável, prazo, labels, arquivos vinculados, pontos de vista (miniaturas clicáveis), comentários (com menções `@`, via `NcRichContenteditable`) e histórico.
  - Integração no viewer: painel lateral com os apontamentos do modelo ou PDF aberto; clicar abre o ponto de vista.
- **Testes:** vitest e e2e (`issues.spec.ts`): criar, comentar, mudar status, filtrar.
- **Aceite:** as ações respeitam `authorization` (botões ocultos quando não permitido).

### Etapa 3.4 — Pontos de vista 3D
- **Tarefas:** `ViewpointService` (frontend) converte o estado da engine ↔ JSON BCF:
  - câmera (perspectiva/ortográfica: `camera_view_point`, `direction`, `up`, `field_of_view` / `view_to_world_scale`);
  - `components.selection` (IfcGuid);
  - `visibility` (`default_visibility` + exceções);
  - `coloring`;
  - `clipping_planes`;
  - snapshot PNG do canvas.
  - Atenção à conversão de eixos (three.js Y-up × IFC Z-up): **ver `docs/research/thatopen.md`**. Se o `Viewpoints` da That Open já gera BCF, usar o dele.
- **Testes:**
  - unitário do conversor com casos de ida e volta (`toBcf(fromBcf(x)) ≈ x`, tolerância 1e-6);
  - e2e: criar o apontamento com elemento selecionado e câmera X → recarregar → abrir → câmera e seleção restauradas;
  - interoperabilidade (fase 3.6): o BCF exportado abre no BIMcollab Zoom ou BIMvision (manual) com a câmera correta.
- **Aceite:** ida e volta exata nos testes; teste manual registrado com screenshot.

### Etapa 3.5 — Marcações 2D em PDF
- **Tarefas:**
  - no `PdfViewer`, as ferramentas pino, retângulo, nuvem, seta e texto (SVG) com coordenadas normalizadas por página;
  - criar o apontamento a partir da marcação → viewpoint `kind=pdf` + snapshot da região/página (PNG);
  - `document_reference` para o PDF (fileId + revisão).
- **Testes:** e2e: criar a marcação na página 2 → reabrir → a página 2 é exibida com a marcação na posição (tolerância de 2 px).
- **Aceite:** funciona após zoom e rotação.

### Etapa 3.6 — Exportar `.bcfzip`
- **Tarefas:** `lib/Bcf/Export/BcfZipWriter.php` (`ZipArchive` + `XMLWriter`) para as versões **3.0** e **2.1**:
  - `bcf.version`, `extensions.xml` (3.0) / `bcf.extensions` (2.1), `documents.xml` (3.0), `<guid>/markup.bcf`, `<guid>/<vp>.bcfv`, snapshots `.png`;
  - viewpoints `pdf`: exportar o snapshot e o `DocumentReference`, mais os dados da marcação em `<guid>/bimcde-pdf-markup.json`. Documentar a limitação (BCF não tem viewpoint 2D nativo).
  - Endpoint `GET /api/v1/projects/{id}/bcf/export?version=3.0&filter=…`.
- **Testes:**
  - validar cada XML gerado contra os XSD do `BCF-XML` (branch `release_3_0` e a tag 2.1), baixados para `tests/contract/bcf-xsd/` (licença registrada), com `DOMDocument::schemaValidate`;
  - teste manual de abertura em 1 visualizador de terceiros.
- **Aceite:** XSD 100% válido para as duas versões.

### Etapa 3.7 — Importar `.bcfzip`
- **Tarefas:** `BcfZipReader`:
  - detecta a versão;
  - valida o XSD (avisos não bloqueantes, registrados);
  - mapeia autores por e-mail para usuários do NC (não encontrado → mantém o texto);
  - política de conflito por GUID: pular, sobrescrever ou duplicar (escolhida na UI);
  - relatório de importação.
  - Proteções: limite de tamanho, rejeitar entradas zip com `..` ou caminhos absolutos (zip-slip), limite de quantidade de arquivos.
- **Testes:**
  - importar os `Test Cases/` do repositório BCF-XML (todos os casos) → sem exceção; contagem de tópicos e comentários conforme o arquivo;
  - zip malicioso (zip-slip, zip-bomb simples) → rejeitado.
- **Aceite:** export → import → export produz XML equivalente (comparação canônica, ignorando datas de modificação).

---

## FASE 4 — Notificações

### Etapa 4.1 — Barramento de eventos do app
- **Tarefas:** eventos tipados em `lib/Event/` (`TopicCreated`, `TopicAssigned`, `TopicStatusChanged`, `CommentAdded`, `UserMentioned`, `ContainerSubmitted`, `ContainerApproved`, `ContainerRejected`, `PackageAuthorized`, `PackageAccepted`, `PackageRejected`, `DueDateApproaching`, `MemberAdded`, `MemberEnded`), disparados pelos serviços via `IEventDispatcher`.
- **Teste:** unitário: cada serviço dispara o evento correto (spy).

### Etapa 4.2 — Notificações (sino)
- **Tarefas:**
  - `lib/Notification/Notifier.php` (`INotifier::prepare` usa `IFactory->get('bimcde', $languageCode)`, `setParsedSubject` com rich objects e links para a obra, o apontamento ou o arquivo);
  - listener converte eventos em notificações para os destinatários certos (responsável, autor, mencionados, líderes da equipe, `lead`/`appointing` conforme a transição);
  - nunca notificar o próprio ator.
- **Testes:**
  - integração: atribuir um apontamento a `ele1` → `GET /ocs/v2.php/apps/notifications/api/v2/notifications` como `ele1` contém o item;
  - `ele1` em pt_BR recebe o texto em português e `arq1` em en, em inglês.
- **Aceite:** matriz evento × destinatário documentada em `docs/notifications.md` e testada.

### Etapa 4.3 — Activity + e-mail
- **Tarefas:**
  - `lib/Activity/{Provider,Setting*,Filter}.php`;
  - os usuários escolhem stream e/ou e-mail por tipo (configurações padrão do Activity);
  - o e-mail usa o digest do Activity.
- **Testes:**
  - integração: gerar o evento → `occ activity:send-mails` → o Mailpit (`GET http://localhost:8025/api/v1/messages`) contém o e-mail no idioma do usuário.
- **Aceite:** as configurações aparecem em "Configurações pessoais › Notificações", traduzidas.

### Etapa 4.4 — Dashboard e prazos
- **Tarefas:**
  - widget "Meus apontamentos e pendências" (`IAPIWidgetV2`): atribuídos a mim, revisões aguardando minha decisão (fase 5) e prazos;
  - `TimedJob` diário que notifica prazos D-3, D-0 e vencidos (idempotente por tópico e dia, registrado no banco).
- **Testes:** integração com prazo amanhã → `occ background-job:execute <id> --force-execute` → notificação criada uma única vez, mesmo rodando duas vezes.

---

## FASE 5 — Fluxo ISO 19650 / ABNT PR 1015

### Etapa 5.1 — Metadados de contêiner
- **Migration:**
  - `containers`: `id`, `project_id`, `team_id`, `container_id` (o ID/nome padronizado), `current_fileid_wip`, `current_fileid_shared`, `current_fileid_published`, `state` (enum **neutro de idioma**: `wip`/`shared`/`published`/`archived`), `shared_rev` (int), `published_rev` (int), `wip_version` (int), `suitability_code`, `classification_code`, `title`, `description`, `created_*`, `updated_*`.
  - `container_revisions` (**somente inserção**): `container_id`, `revision`, `state`, `fileid`, `nc_version_id`, `sha256`, `size`, `actor_uid`, `decided_at`, `decision` (`approved`/`rejected`/`authorized`/`accepted`/`archived`), `comment`, `checklist_result` json.
  - `suitability_codes` por obra: `code`, rótulo pt e en, `state` a que se aplica.
- **Padrões de adequação** (texto original nosso, não copiado da norma):
  - em C: "Para coordenação", "Para informação", "Para revisão e comentários";
  - em P: "Para aprovação contratual", "Para execução", "Como construído".
- **Regras de código** (PR 1015 §6.3):
  - **Banco e lógica sempre neutros de idioma.** Guardam o enum do estado e os números (`state=shared`, `rev=2`, `version=4`). **Nenhuma letra ou rótulo é gravado no banco** (o histórico `container_revisions` guarda `state` + `rev_number` + `version_number`).
  - **Exibição localizada** por `StateFormatter` (PHP) e `stateFormatter.ts` (JS), no idioma do usuário que está vendo. A letra do estado é uma string traduzível com contexto (`$l->t('E')` não serve; usar uma string completa como `t('bimcde', 'state-letter:wip')` ou o mecanismo de contexto disponível, conforme a pesquisa):

    | enum | pt_BR (PR 1015) | en |
    |---|---|---|
    | `wip` | Em andamento — **E** | Work in progress — **W** |
    | `shared` | Compartilhado — **C** | Shared — **S** |
    | `published` | Publicado — **P** | Published — **P** |
    | `archived` | Arquivado — **A** | Archived — **A** |

  - Código exibido = letra + revisão com 2 dígitos [+ `.` + versão com 2 dígitos]. Ex.: o mesmo registro aparece como `C02.04` em pt_BR e `S02.04` em en. Outros idiomas definem as letras no próprio arquivo de tradução.
  - **Documentos oficiais** (transmittal PDF, export CSV/XLSX, `.bcfzip`, nomes de pasta em `03_ARQUIVADO/<ID>/<REV>`): usam o **idioma da obra** (configuração `document_language` da obra, padrão = idioma de quem a criou), para que o mesmo documento não saia com códigos diferentes conforme quem o gerou. A exportação permite escolher outro idioma explicitamente e registra no cabeçalho qual idioma ou letras foram usados.
  - A pasta de arquivamento usa o código no idioma da obra **gravado no momento do arquivamento**. O caminho fica salvo no banco, porque pastas não podem "mudar de nome" com o idioma.
  - Exibição: "C02 — Compartilhado (Para coordenação)" em pt_BR e "S02 — Shared (For coordination)" em en.
  - Risco de comunicação (R-26): dois usuários em idiomas diferentes falam "C02" e "S02" do mesmo item. Mitigação: o tooltip mostra o equivalente no outro idioma, e a busca aceita as duas formas.
  - versões de WIP = revisão-alvo + `.NN`, derivadas das versões nativas do NC desde a última revisão.
  - Revisão e versão **nunca** são escritas no nome do arquivo.
- **Testes:**
  - unitário do `RevisionCalculator` (neutro): sequência wip → shared#1 → (wip v1, v2) → shared#2 → published#1 → shared#3 → published#2; arquivamento mantém os números e passa a `archived`;
  - unitário do `StateFormatter`: a mesma sequência renderiza `E → C01 → C02.01 → C02.02 → C02 → P01 → C03 → P02` em pt_BR e `W → S01 → S02.01 → S02.02 → S02 → P01 → S03 → P02` em en;
  - e2e: `ele1` (pt_BR) vê "C01 — Compartilhado" e `arq1` (en) vê "S01 — Shared" no mesmo arquivo;
  - o transmittal gerado por `arq1` (en) numa obra com `document_language=pt_BR` sai com C01, a menos que outro idioma seja escolhido explicitamente.

### Etapa 5.2 — Convenção de nomenclatura (ID do contêiner)
- **Tarefas:**
  - Configuração por obra: delimitador (padrão `-`), lista ordenada de campos `{key, label pt/en, required, pattern|codes[]}`.
  - Template padrão sugerido: `Obra-Originador-Volume-Nível-Tipo-Disciplina-Número`, com listas de códigos editáveis. O conteúdo das listas é nosso ou do usuário, não copiado de norma.
  - `NamingValidator::validate(filename): ValidationResult` (erros por campo, traduzidos).
  - A validação roda:
    - ao enviar para revisão (bloqueante);
    - opcionalmente ao salvar no WIP (aviso, via listener `NodeWrittenEvent` → notificação, sem bloquear).
  - Classificação: importar a tabela NBR 15965 (ou outra) via CSV fornecido pelo usuário (`code;descricao`), com seletor com busca.
- **Testes:** unitários com ≥ 20 nomes válidos e inválidos; e2e da tela de configuração.
- **Aceite:** um nome inválido impede o envio para revisão, com mensagem que diz qual campo está errado.

### Etapa 5.3 — Decisão A: verificar → revisar → aprovar para compartilhamento
- **Máquina de estados** (`lib/Workflow/ContainerStateMachine.php`, tabela de transições declarativa):

  | De | Ação | Quem | Pré-condições | Efeitos |
  |---|---|---|---|---|
  | E | `submit_for_review` | team_member/team_lead da equipe dona | nome válido, metadados obrigatórios, checklist QA automático ok | **congela o conteúdo**: copia o arquivo do WIP para a área de preparação `CDE/<OBRA>/_STAGING/<revisãoPendenteId>/<ID>.<ext>` (não compartilhada com ninguém) e grava sha256 e size; cria a revisão pendente; notifica os líderes da equipe. Edições posteriores no WIP **não** afetam o que está em revisão (R-04). |
  | E (pendente) | `approve_share` | team_lead da equipe (≠ autor, configurável) | checklist de revisão preenchido (5.7); sha256 do staging confere | **copia** staging → `01_COMPARTILHADO/<EQ>/<ID>.<ext>`; se existia revisão C anterior, **antes** copia-a para `03_ARQUIVADO/<EQ>/<ID>/<REV>/`; nova revisão `Cnn`; confere sha256 do destino; registro imutável; apaga o staging; evento |
  | E (pendente) | `reject_share` | team_lead | motivo obrigatório + alterações requeridas (opcionalmente cria apontamentos BCF vinculados — ISO-12) | volta para E; notifica o autor |
  | C | `withdraw_to_wip` | team_lead | — | a revisão C continua visível (é histórico); o trabalho segue no WIP; não apaga nada |

- **Implementação:**
  - Os revisores veem o conteúdo em staging **pelo app** (`GET /api/v1/reviews/{id}/content`, que lê como a conta de serviço depois de verificar o papel), nunca por um share.
  - **Execução assíncrona (R-05):**
    - arquivos acima do limite configurável (padrão 50 MB) ou pacotes com mais de 5 itens são processados por um `QueuedJob`;
    - a UI mostra "Processando…" e notifica ao concluir;
    - o estado `processing` impede ações concorrentes;
    - o job é idempotente: retomar após uma queda não duplica cópias, porque verifica o destino e o sha256 antes de copiar;
    - o guia do admin exige o cron do sistema a cada 5 min (ou o worker `occ background-job:worker`, se disponível no NC 35).
  - `WorkflowService` executa como a conta de serviço (`IRootFolder->getUserFolder(cde)`);
  - lock via `ILockingProvider` no arquivo-fonte e no destino;
  - transação no banco;
  - em falha de arquivo: compensação (remover cópias parciais) e o registro `failed` na auditoria;
  - checksum calculado em stream (`hash_init('sha256')`) na origem e no destino; se diferirem → falha.
- **UI:**
  - botão "Enviar para revisão" na sidebar CDE e no viewer;
  - fila "Aguardando minha decisão" (página da obra + widget);
  - tela de decisão com comparação visual com a revisão anterior (viewer lado a lado) e o checklist.
- **Testes de integração:**
  - caminho feliz completo;
  - rejeição;
  - autor = aprovador (bloqueado se configurado);
  - `ele1` tentando aprovar → 403;
  - falha injetada na cópia (destino somente leitura simulado) → nenhum estado inconsistente (banco e arquivos verificados);
  - duas aprovações concorrentes → uma vence e a outra recebe 409;
  - o autor altera o arquivo no WIP depois do envio → o conteúdo aprovado é o do envio (comparar sha256);
  - arquivo de 300 MB → aprovação vai para a fila; matar o processo no meio da cópia e rodar o job de novo → estado final correto, sem duplicatas;
  - o arquivo em `01_COMPARTILHADO` é somente leitura para todos (PROPFIND).
- **Aceite:** ISO-03, 06, 07 e 09 atendidos e demonstrados no test-report.

### Etapa 5.4 — Histórico, auditoria e visualização de metadados
- **Tarefas:**
  - sidebar CDE: estado, revisão, versão de WIP, adequação, classificação e a linha do tempo de revisões (quem, quando, decisão, comentário, checksum), com links para abrir cada revisão arquivada;
  - tags de sistema não atribuíveis por usuários ("CDE: Compartilhado" etc.) espelhando o estado, para busca e filtro nativos do Files (`ISystemTagManager`, `userVisible=true`, `userAssignable=false`);
  - colunas de estado e revisão **só numa View própria "CDE"** registrada no Files (`getNavigation().register(new View({columns}))`). O `@nextcloud/files` 4.x não permite colunas nas views nativas (pesquisa 0.4, `nc35-frontend.md` §3.2). Nas views nativas o estado aparece pela tag de sistema e pela sidebar.
- **Teste:** e2e: depois da aprovação, a sidebar mostra C01, o aprovador e a data; a busca pela tag encontra o arquivo.

### Etapa 5.5 — Decisão B: pacotes de entrega, autorização e aceitação
- **Tarefas:**
  - Entidade `packages` (`id`, `project_id`, `title`, `milestone`, `state`: `draft` → `submitted` → `authorized` → `accepted` | `rejected`, `created_by`) e `package_items` (`container_id`, `revision`).
  - Transições:

    | De | Ação | Quem | Efeito |
    |---|---|---|---|
    | draft | `submit` | team_lead ou lead | itens congelados (as revisões C atuais) |
    | submitted | `authorize` / `reject` | `lead` | decide sobre o **pacote inteiro** (ISO-08); motivo obrigatório na rejeição |
    | authorized | `accept` / `reject` | `appointing` | ao aceitar: cada item é copiado para `02_PUBLICADO/<EQ>/<ID>.<ext>` com revisão `Pnn`; o P anterior é arquivado antes; registro imutável |

  - Uma rejeição volta os itens para tratamento no WIP; as revisões C permanecem.
  - Relatório do pacote (GRD/transmittal) em PDF, gerado no servidor: lista de itens, revisões, checksums e decisões com usuário e data. Biblioteca PHP de PDF com licença compatível (ex.: `tecnickcom/tcpdf`, LGPL) → ADR.
- **Testes:** integração do fluxo completo; `appointing` tentando autorizar → 403; aceitação parcial impossível pela API; o PDF do transmittal é gerado e contém todos os IDs (`pdftotext` no teste).
- **Aceite:** ISO-08 atendido; o arquivo publicado é somente leitura e o `leitor1` o vê em `<Obra> – Publicado`.

### Etapa 5.6 — Arquivamento e retenção
- **Tarefas:**
  - ação `archive` (admin) para qualquer contêiner em qualquer estado (ISO-09): copia para `03_ARQUIVADO/...` e marca o estado A;
  - configuração de prazo de retenção por obra (informativo, com alerta antes do vencimento; nunca apaga automaticamente);
  - encerramento da obra: `status=closed` → todos os shares viram somente leitura, o WIP é arquivado e um relatório final é gerado.
- **Testes:** integração; depois do encerramento, nenhuma escrita é possível para nenhum membro (matriz WebDAV).

### Etapa 5.7 — Critérios de revisão (19650-4 §7) e verificações automáticas
- **Tarefas:**
  - Checklist configurável por obra, agrupado nas categorias do ISO-13: CDE, Conformidade, Continuidade, Comunicação, Consistência e Completude. Os itens são editáveis, com texto padrão nosso.
  - Verificações automáticas que preenchem o checklist:
    - nome válido (5.2);
    - metadados obrigatórios presentes;
    - para IFC: lê o cabeçalho STEP (`FILE_SCHEMA`: IFC2X3/IFC4/IFC4X3) e confere com o esquema exigido pela obra;
    - tamanho e sha256 registrados (comunicação);
    - comparação com a revisão anterior (contagem de elementos por tipo, na fase de viewer: no cliente, usando fragments);
    - opcional: validação IDS com `IDSSpecifications` da That Open, quando a obra tiver um `.ids` em `04_REFERENCIA`.
  - O resultado é salvo em `checklist_result` da revisão.
- **Testes:** unitários do parser de cabeçalho IFC (fixtures 2x3, 4 e 4x3); integração com o checklist bloqueando a aprovação quando um item obrigatório falha.

### Etapa 5.8 — Plano de entregas (TIDP/MIDP)
- **Tarefas:**
  - Tabela `deliverables`: `project_id`, `team_id`, `container_id` previsto, título, marco, data prevista, responsável, estado-alvo (C/P), vínculo com o contêiner real.
  - TIDP = visão por equipe; MIDP = consolidado.
  - Importação e exportação CSV/XLSX (PhpSpreadsheet, MIT).
  - Indicadores: previsto × realizado por marco e atrasos (alimenta o widget e as notificações D-3).
- **Testes:** importar CSV → itens criados; aprovar um contêiner com o ID previsto → o entregável fica "entregue".

### Etapa 5.9 — Troca de metadados (PR 1015 §7)
- **Tarefa:** exportação de registro de documentos (CSV/XLSX) com ID, título, estado, revisão, adequação, classificação, datas, checksum e caminho; importação de metadados por CSV (dry-run + relatório).
- **Teste:** export → editar uma coluna → import com dry-run mostra a diferença → executar aplica.

### Etapa 5.10 — Segurança (19650-5) e encerramento de participação
- **Tarefas:**
  - "Encerrar participação" (já existe desde a 1.7) gera um relatório do que o membro acessou ou recebeu (da auditoria) e revoga os grupos;
  - auditoria opcional de downloads e visualizações em obras sensíveis (listener de leitura ou do viewer; documentar o custo);
  - exportação da trilha de auditoria assinada com hash encadeado (cada registro contém o hash do anterior, o que torna adulterações detectáveis);
  - `occ bimcde:audit:verify`.
- **Testes:** alterar manualmente um registro no banco → `audit:verify` acusa.
### Etapa 5.11 — Verificação de integridade e consistência `[N2→N3]`
- **Objetivo:** detectar adulteração ou divergência nas áreas controladas (R-02, R-09).
- **Tarefas:**
  - `TimedJob` diário (e `occ bimcde:integrity:verify [<code>] [--full]`) que, para cada revisão C/P/A registrada, confere:
    - o arquivo existe;
    - `size` igual;
    - `sha256` igual (no modo `--full`; o diário amostra 10% + todos os alterados desde a última execução, pelo `mtime`/etag do cache);
    - não há arquivo "órfão" (presente na área mas sem registro no banco).
  - Divergência → auditoria crítica + notificação aos admins da obra + estado `integrity_warning` visível na sidebar.
  - `occ bimcde:consistency:check`: banco × arquivos × shares × grupos (inclui as verificações do `repair`, só leitura).
- **Testes:** alterar um arquivo em `02_PUBLICADO` diretamente como `cde` → o verify acusa; apagar um registro do banco → acusa o órfão.
- **Docs:** runbook "o que fazer quando a integridade falha" (restaurar de versão, lixeira ou backup).

- **Aceite + release v0.5-beta:**
  - demonstração ponta a ponta (roteiro em `docs/demo-script.md`): criar obra → equipes → WIP → enviar → aprovar (C01) → apontamento → nova versão → C02 → pacote → autorizar → aceitar (P01) → arquivar → relatório.

---

## FASE 6 — (ADIADA, fora do escopo da v1) Integrações externas via API

> **Decisão do usuário:** nesta versão **não haverá acesso externo via API**. As specs da buildingSMART (Foundation, BCF-API, Documents API) servem **apenas como referência** para desenhar os fluxos e o modelo de dados internos (etapa 0.4, item 6, e o `docs/research/opencde.md`).
>
> Regras para TODAS as fases:
> - nenhuma rota com `#[PublicPage]`, `#[CORS]` ou que aceite token Bearer/OAuth;
> - todas as rotas do app exigem sessão do Nextcloud + CSRF (padrão do framework), exceto o necessário para a própria UI;
> - a troca de dados com outros softwares é feita apenas por **arquivos**: `.bcfzip` (fase 3) e CSV/XLSX de metadados (5.9);
> - teste automático em 7.2: varrer `appinfo/routes.php` e os atributos dos controllers e falhar se aparecer `PublicPage`, `CORS` ou `NoCSRFRequired` fora de uma lista branca revisada (deve ficar vazia ou conter só o necessário para downloads da própria UI).
>
> O conteúdo abaixo fica **apenas como registro** para uma futura v2, que exigirá um novo ADR (incluindo a questão de tokens sem escopo). **O agente executor não implementa nada desta fase.**

### Etapa 6.1 — Foundation API 1.1 + OAuth2 (futuro)
- **Tarefas:**
  - `GET /apps/bimcde/foundation/versions` (pública): `[{api_id:"foundation",version_id:"1.1",api_base_url:…},{api_id:"bcf",version_id:"3.0",…},{api_id:"documents",version_id:"1.0",…}]`.
  - `GET /foundation/1.1/auth`: `oauth2_auth_url` = `/apps/oauth2/authorize`, `oauth2_token_url` = `/apps/oauth2/api/v1/token`, `supported_oauth2_flows: ["authorization_code_grant"]`, sem registro dinâmico (o app `oauth2` do NC não oferece). O cliente é registrado pelo admin em Configurações › Segurança › OAuth 2.0. Documentar o passo a passo.
  - `GET /foundation/1.1/current-user` → `{id, name}`.
  - Os controllers BCF e Documents passam a aceitar Bearer: confirmar na pesquisa que o token OAuth2 do NC autentica rotas de app; usar `#[NoCSRFRequired]` + `#[CORS]` nesses controllers.
  - Respeitar ETag/If-None-Match, o corpo de erro padrão, datas RFC 3339 e campos desconhecidos ignorados.
- **Testes:**
  - script `tests/Contract/oauth-flow.sh` (curl: authorize com sessão → code → token → chamada a `current-user`);
  - teste de contrato com o schema `error.json`.

### Etapa 6.2 — BCF-API 3.0 completa (futuro)
- **Tarefas:** completar sobre a fase 3:
  - `GET /bcf/versions`;
  - `projects` (lista, detalhe, extensions);
  - `topics/{guid}/snippet` (via `IAppData`);
  - `files_information` e `topics/{guid}/files`;
  - `events` (topics/comments, a partir da tabela de auditoria);
  - `documents` (GET/POST);
  - links de arquivo no esquema `open-cde-documents://`, quando a Documents API estiver ativa.
- **Testes:** contrato (todos os schemas) + interoperabilidade com um plugin BCF-API (BCF Manager/BIMcollab ou similar disponível ao usuário) e com o cliente de exemplo `rvestvik/BcfApiExampleClient`. Registrar no test-report.

### Etapa 6.3 — Documents API 1.0 (futuro)
- **Tarefas** (seguir o `swagger.yaml` da branch `release_1_0` à risca):
  - `POST /documents/1.0/select-documents` → `select_documents_url` (página do app com navegador de contêineres C/P visíveis ao usuário; uso único; expira) → redireciona o navegador para o `callback.url` com `selected_documents_url` → `GET` retorna `documents[]` com `links` (`document_version`, `metadata`, `download`, `versions`).
  - `POST /upload-documents` → `upload_ui_url` (usuário escolhe a equipe e a pasta WIP e confirma os nomes) → redireciona → `POST upload_documents_url` → `documents_to_upload[]` com `upload_file_parts` (PUT em partes com `Content-Range` para uma área temporária em `IAppData`/uploads) → `upload-completion` monta o arquivo, grava no WIP (nova versão NC = nova versão `.NN`) e retorna `DocumentVersion`; `upload-cancellation` limpa.
  - `POST /document-versions` (`document_ids`) → última versão de cada.
  - Mapeamento: `document_id` = `container.id` (estável); `version_number` = revisão (`C02`/`P01`) ou versão de WIP; `version_index` = sequencial.
- **Testes:** contrato com o swagger (validar respostas com o `league/openapi-psr7-validator`, dev); interoperabilidade com o **Dangl.OpenCDE** (cliente de referência).
- (futuro) Aceite: fluxo download e upload completo com o cliente de referência.

---

## FASE 7 — Endurecimento e publicação

### Etapa 7.1 — Desempenho e robustez
- Massa sintética: 50 obras, 5.000 contêineres e 10.000 apontamentos.
- Metas:
  - listagem de apontamentos < 500 ms;
  - PROPFIND sem regressão > 15%;
  - viewer: IFC de 200 MB carrega na segunda vez < 20 s na VM.
- Rodar `EXPLAIN` nas consultas principais e criar índices faltantes (nova migration).
- Índices únicos pendentes (nova migration): `bimcde_acl_rules (project_id, role, team_id, path)` e índice em `bimcde_members (principal_type, principal_id)`. Tratar `UniqueConstraintViolationException` como atualização em `AclService::setRule`.

### Etapa 7.2 — Segurança
- Rodar a skill `/security-review` e checklist OWASP:
  - IDOR em todas as rotas (teste automatizado que tenta acessar recursos de outra obra);
  - zip-slip;
  - XSS nos comentários (sanitização no render);
  - CSRF;
  - rate limit (`#[UserRateLimit]`) em importações.
- Corrigir tudo que for *high*/*critical*.

### Etapa 7.3 — Atualização e compatibilidade
- Teste de upgrade do app (v0.x → v1.0 com dados).
- Teste com NC 35.0.x mais recente.
- Plano para NC 36: rodar a suíte na beta e ajustar o wrapper (se existir).

### Etapa 7.4 — Documentação final
- `docs/user-guide/{pt_BR,en}`: obras, WIP, fluxo de estados, apontamentos, viewer.
- `docs/admin-guide/{pt_BR,en}`: instalação, conta proprietária das obras, backup.
- `docs/api.md`: rotas internas (não públicas).
- `docs/architecture.md` atualizado.
- `CHANGELOG.md`.
- Screenshots em pt e en.

### Etapa 7.5 — App Store
- Gerar a chave e o CSR e registrar o app em `apps.nextcloud.com` (o usuário faz o login e a submissão).
- `make appstore`: build de produção, exclui dev/tests/docs, assina com `occ integrity:sign-app`.
- Release no GitHub com o tarball, publicada na loja como beta e depois estável.
- **Aceite:** instalação pela loja numa instância limpa NC 35 funciona e a verificação de integridade passa.

---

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
| R-11 | **Máscara de storage (camada 2) é *fail-open*:** se o app for desabilitado (ex.: atualização para NC 36 com `max-version=35` desabilita o app automaticamente), os usuários das obras legadas voltam a ter **escrita total**. | M | A | ADR-001 registra; modo legado é **transitório** e recomenda-se migrar para a estrutura ISO; o guia de upgrade manda atualizar o app **antes** do NC | Por isso a camada 1 (shares nativos), que é *fail-safe*, é o modelo principal. Risco aceito pelo usuário (ADR-001, 2026-12-04). |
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

## L. Lições aprendidas pré-registradas (semente de `LESSONS.md`)
1. **Container efêmero:** commit e push frequentes. A instância NC é recriável por script; os dados de dev são descartáveis.
2. **`occ` sempre como `www-data`** (`dev/occ`). Rodar como root cria arquivos com dono errado e quebra o NC.
3. **Strings traduzíveis** precisam ser literais em `t()`. Concatenar ou usar variável quebra a extração.
4. **Migrations são imutáveis** depois de mergeadas; sempre criar uma nova.
5. **CSP do NC** bloqueia WASM e workers `blob:` por padrão. Usar `AddContentSecurityPolicyEvent` apenas nas páginas do app.
6. **API privada (`OC\…`)** só no wrapper de storage, isolada em `lib/Storage/`, com testes de matriz. Nada de `OC\` no resto do código; o Psalm deve acusar.
7. **Nunca mover ou apagar** arquivos do usuário em migrações ou transições: copiar, verificar o checksum e só então registrar.
8. **Não confiar no cliente:** `fileId` e caminho sempre resolvidos via `getUserFolder($uid)`.
9. **Testes de permissão** sempre pelos 3 canais (UI, WebDAV, cliente de sync). O comportamento difere.
10. **Normas ABNT/ISO** são licenciadas: nunca commitar PDF ou texto literal; só paráfrase com número da cláusula.
11. **Repositório público:** dados fictícios sempre; nunca colar logs da produção, prints com nomes reais ou e-mails pessoais. Na dúvida, não commitar e perguntar.
12. **Fluxo de revisão:** sempre revisar e aprovar o conteúdo **congelado** (staging), nunca o arquivo vivo do WIP.
13. **Conta de serviço** é infraestrutura crítica: nunca usá-la para login interativo nem excluí-la; todo teste destrutivo é feito numa instância descartável (`dev/reset.sh`).

---

## V. Verificação geral (fim de cada fase)
- Suítes: unit, integração (WebDAV/OCS), contrato (formato JSON BCF + XSD do BCF-XML), e2e (Playwright), l10n-check e lint, todas verdes no CI.
- Roteiro de demonstração da fase executado na instância de dev, com evidências (screenshots en e pt) em `docs/test-reports/fase-N.md`.
- `PROGRESS.md` atualizado; `LESSONS.md` revisado; tag `v0.N` criada.

## Pendências com o usuário antes de iniciar
1. ~~Criar e anexar o repositório GitHub~~ — feito (`hasgbr/nextcloud-bim-cde`).
2. Confirmar o ID do app (`bimcde`) e o nome exibido.
3. Ciência e aceite dos riscos residuais R-01 e R-02 e do pré-requisito de backup.
4. Aprovar o ADR-001 (máscara) ao fim da etapa 0.9.
5. Fornecer, quando chegar a fase 5, a tabela de classificação (NBR 15965) em CSV e a convenção de nomenclatura usada pela empresa, se já existir.
