# Relatório consolidado — Fase 1: obras, equipes, estrutura ISO e permissões

- **Etapas:** 1.1 a 1.10 · **Ambiente:** Nextcloud 35.0.3 (instância de dev, contas fictícias do seed e contas descartáveis de teste)
- **Fontes:** relatórios `docs/test-reports/1.1.md` a `1.10.md`, `PROGRESS.md`, `CHANGELOG.md`, `LESSONS.md`, `docs/adr/*.md` e `docs/PLANO.md` (fase 1 e seção R).
- **Regra deste documento:** os números são copiados dos relatórios de cada etapa, citando a etapa. Onde os relatórios se contradizem ou não comprovam algo, isso está dito na seção 9.

## 1. Resumo

- A fase entregou o CDE dentro do Nextcloud 35: obras com estrutura ISO (`00_GESTAO` a `04_REFERENCIA`), WIP por equipe fora da árvore da obra e grupos nativos gerenciados (camada 1, ADR-003).
- Participações por papel (`admin`, `appointing`, `lead`, `team_lead`, `team_member`, `reader`) com serviços de domínio testados em PHP puro (1.2) e API OCS interna (1.5).
- Comandos `occ` de gestão, diagnóstico e reparo (1.4), e importação e migração de obras legadas que copiam com verificação de sha256 e não movem nem apagam arquivos (ADR-004).
- Máscara de storage (camada 2) restrita ao modo legado, com *fail-closed* em erro de cálculo; o *fail-open* com app desabilitado foi aceito no ADR-001 (1.6).
- Interface Vue (obras, equipes, membros, permissões, auditoria) e aba CDE no app Arquivos, em pt_BR e en (1.7 e 1.8).
- Segurança (1.9): conta de serviço protegida com login bloqueado, obra sensível, encerramento de participação na exclusão de conta e reparo de grupo excluído.
- Trava contra exclusão da conta dona em duas etapas, lixeira da obra com restauração assíncrona, e registro do teste de backup (1.10). A trava foi provada com contas protegidas descartáveis; o teste na conta `cde` real não foi feito.
- Os relatórios registram resultado OK em todas as suítes, com a ressalva da seção 9 sobre a contagem final da suíte server.
- Ficam em aberto: decisões do usuário (seção 6), aceite dos riscos R-01, R-02 e R-11 (seção 5), a revisão N3 de fim de fase (seção 7) e os pré-requisitos da tag v0.1-alpha (seção 8).

## 2. Tabela por etapa

PR: os números vêm do histórico de merges do repositório (os relatórios por etapa não os registram).

| Etapa | PR | Entrega | Testes e resultado | Relatório |
|---|---|---|---|---|
| 1.1 | #10 | Migrations e entidades `bimcde_*` (obras, equipes, membros, shares, regras, auditoria somente inserção) | Unitários: 10 testes (1.1). Suíte server: 8 testes, 51 asserções. Lint e cs OK | [1.1.md](1.1.md) |
| 1.2 | #11 | `ProjectAccessService`, `PathRuleResolver`, `Permission`, `Role`, `AuditService` | Unitários: 81 testes, 195 asserções. Suíte server: 10 testes, 63 asserções. Cobertura 100% nas classes críticas (mínimo 90%). Psalm via CI | [1.2.md](1.2.md) |
| 1.3 | #12 | Criação de obra (camada 1): `ProjectService`, `MemberService`, grupos e shares nativos, templates `iso-ptbr`/`iso-en`, compensação em ordem inversa (ADR-003) | Unitários: 106 testes. Suíte server: 17 testes. Matriz WebDAV (acesso por papel) e cliente de sync OK. Psalm via CI | [1.3.md](1.3.md) |
| 1.4 | #13 e #14 | Comandos `occ`: `project`, `team`, `member`, `access:check`, `repair`; parte 2 com `import-legacy`, `migrate-legacy` e `compare-trees.py` (parte 2 em PR separado) | Unitários: 106 testes. Suíte server: 21 testes (parte 1); 24 testes após a parte 2. Lint, cs e l10n OK. Psalm via CI | [1.4.md](1.4.md) |
| 1.5 | #15 | API OCS interna de obras, equipes, participações, simulador e auditoria; `openapi.json` | Unitários: 106 testes. Suíte server: 28 testes, 515 asserções. OpenAPI gerado. Não vazamento de obra alheia comprovado (403 idêntico ao de obra inexistente). Psalm via CI | [1.5.md](1.5.md) |
| 1.6 | #16 | Máscara definitiva para obras legadas (camada 2, adendo do ADR-001): `bimcde:project:mask`, `bimcde:acl:set` e `bimcde:acl:list` | Unitários: 137 testes. Suíte server: 49 testes (matriz do spike como suíte permanente). Desempenho PROPFIND: diferença de −2,6% a +4,0%. Psalm local com stubs OK | [1.6.md](1.6.md) |
| 1.7 | #17 | Interface Vue: lista, assistente "Nova obra" em 5 passos, abas Membros, Equipes, Permissões e Auditoria; `ProjectCreators` | Unitários: 137 testes. Suíte server: 51 testes (2 ignorados por flag). Vitest: 11 testes. Playwright: 4 testes. axe sem violações serious ou critical (um achado de foco corrigido). Bundle de 165 KB gzip | [1.7.md](1.7.md) |
| 1.8 | #18 | Aba CDE no app Arquivos e rota `GET …/files/{fileId}/context` (404 para item invisível ou inexistente) | Unitários: 137 testes. Suíte server: `FileContextApiTest`, 3 testes (suíte completa "ver CI do PR"). Vitest: 16 testes. Playwright: 3 testes. axe sem violações serious ou critical. Bundle de 50 KB gzip | [1.8.md](1.8.md) |
| 1.9 | #19 | Conta de serviço protegida (`bimcde:service-account:harden`), obra sensível (`bimcde:project:sensitive`), eventos de exclusão de conta e de grupo, job de revogação de tokens e setup check de conta e retenção | Unitários: 147 testes. Suíte server: 63 testes; uma falha corrigida e reexecutada. Psalm OK. l10n pt_BR completo. Revisão de segurança N3: um achado alto e vários médios corrigidos | [1.9.md](1.9.md) |
| 1.10 | #20 | Trava de exclusão da conta protegida (prioridade 1000), destrava em 2 etapas, `bimcde:backup:mark-verified`, lixeira da obra com restauração assíncrona e setup check de retenção | Unitários: 154 testes, 314 asserções. Suíte server: 78 testes, 976 asserções, 2 ignorados (antes das correções da revisão N3). Vitest: 18 testes. Psalm OK. l10n OK. Ver seção 9 | [1.10.md](1.10.md) |

## 3. Totais atuais conhecidos

Fonte: relatório 1.10, o mais recente.

| Item | Total | Observação |
|---|---|---|
| Testes unitários (PHPUnit) | 154 testes, 314 asserções | 1.10 |
| Suíte server (Nextcloud carregado) | 78 testes, 976 asserções, 2 ignorados | 1.10. Execução completa antes das correções da revisão N3. Depois foram reexecutados apenas os testes de `AccountDeletionLockTest` e `ProjectTrashTest` (12 testes, 111 asserções) |
| Vitest | 18 testes | 1.10 (16 em 1.8, mais 2 da aba da lixeira; reexecução não registrada) |
| Playwright (e2e) | 7 testes registrados | 1.7 (4) e 1.8 (3). O 1.8 cita "e2e total 10", número não detalhado (ver seção 9) |
| Psalm | sem erros | 1.9 e 1.10 (local); demais etapas, "ver CI" |
| l10n | OK | 1.9 e 1.10 |
| Cobertura | 100% nas classes críticas, mínimo 90% | 1.2 (`PathRuleResolver`, `ProjectAccessService`, `AuditService`, `Permission`, `Role`) |

## 4. Decisões de arquitetura da fase

| ADR | Título | Status | Observação |
|---|---|---|---|
| [ADR-001](../adr/ADR-001-mascara-storage.md) | Máscara de permissões no storage (camada 2) | aceito em 2026-12-04, aprovado pelo usuário | Fail-open com app desabilitado aceito (R-11). Adendo de implementação na 1.6 |
| [ADR-002](../adr/ADR-002-pipeline-l10n.md) | Pipeline de traduções próprio (`dev/tools/l10n.py`) | aceito (etapa 0.7, 2026-12-04) | Usado em todas as etapas da fase |
| [ADR-003](../adr/ADR-003-criacao-obra-camada1.md) | Criação de obra: compensação, conta de serviço nos grupos e montagens | aceito (etapa 1.3, 2026-12-05) | Substitui a transação de banco do plano pela compensação explícita |
| [ADR-004](../adr/ADR-004-legado.md) | Importação e migração de obras legadas | aceito em 2026-12-05 pelo agente, sob a autorização geral do usuário | Aceite confirmado pelo usuário em 2026-12-05 |

Não há ADR novo nas etapas 1.9 e 1.10. O índice está em [`docs/adr/README.md`](../adr/README.md).

## 5. Riscos

### R-01 — Conta dona como ponto único de falha (impacto alto)

- **Como o plano descreve:** se um administrador excluir a conta `cde`, o Nextcloud apaga os arquivos de todas as obras. Mitigação prevista na etapa 1.10: trava real no listener de prioridade máxima, nas vias UI, OCS e `occ`, com destrava em duas etapas pelo terminal. Mais setup checks e verificação de integridade (5.11). Rotas não bloqueáveis: `transfer-ownership` e acesso direto a disco ou banco. O backup diário com teste de restauração continua obrigatório.
- **O que a implementação faz hoje (relatórios):**
  - Trava implementada e testada com contas protegidas descartáveis, nas três vias (1.10).
  - Destrava em duas etapas, válida por 10 minutos e para uma única exclusão (1.10).
  - Comando `bimcde:backup:mark-verified` e setup check de backup com prazo de 180 dias (1.10).
  - Setup check de retenção `auto` (1.10).
- **Lacunas:**
  - O teste na conta `cde` real não foi feito; depende de autorização explícita do usuário (1.10).
  - A verificação de User retention não foi feita (1.9 deixou para a 1.10; o 1.10 não a registra).
  - A verificação de integridade (5.11) é da fase 5 e não existe ainda.
  - Nenhum relatório registra a execução de um teste de restauração de backup.
- **Pergunta de aceite pendente:** "Você aceita o risco residual de R-01, com a trava validada apenas em contas descartáveis, as rotas não bloqueáveis documentadas e o backup como dependência?"

### R-02 — Bypass do fluxo por acesso como `cde` ou por administrador com acesso direto (impacto alto)

- **Como o plano descreve:** arquivos em C, P e A podem ser alterados fora do fluxo. Mitigações previstas: login bloqueado (1.9), integridade por sha256 (5.11), auditoria com hash encadeado (5.10) e recomendação do app `admin_audit`. A auditoria só detecta; não impede.
- **O que a implementação faz hoje (relatórios):**
  - Login da conta de serviço bloqueado por listener, com a conta protegida (1.9).
  - Auditoria somente inserção, sem encadeamento de hash (1.1). Não há hash encadeado.
  - Integridade (5.11) e encadeamento (5.10) são da fase 5; não foram feitos.
  - A recomendação do `admin_audit` não consta nos relatórios.
- **Pergunta de aceite pendente:** "Você aceita que, até as etapas 5.10 e 5.11, R-02 fique apenas com o bloqueio de login e a auditoria sem encadeamento?"

### R-11 — Máscara *fail-open* quando o app é desabilitado (impacto alto)

- **Como o plano descreve:** se o app for desabilitado (por exemplo, no upgrade para uma versão do Nextcloud com `max-version=35`), os membros de obras legadas voltam a ter escrita total. Mitigações previstas: guia de upgrade que manda atualizar o app antes do Nextcloud, setup check e aviso na interface do modo legado. A camada 1 é *fail-safe* e é o modelo principal.
- **O que a implementação faz hoje (relatórios):**
  - ADR-001 registra o risco, e o usuário o aceitou em 2026-12-04.
  - A máscara é ligada por obra, com `bimcde:project:mask --enable`, e só vale para obras legadas (1.6).
  - Erro no cálculo da máscara resulta em *fail-closed* (1.6).
  - Teste de app desabilitado: *fail-open* confirmado, como previsto (spike 0.9, teste 18; `testRulesAndDisable` na 1.6).
- **Lacunas:**
  - Setup check do R-11 e aviso na interface do modo legado: o 1.6 registra "fica para depois, 1.9", mas o 1.9 não os lista.
  - Guia de upgrade, com a ordem "app antes do Nextcloud": não consta nos relatórios.
- **Pergunta de aceite pendente:** "Você confirma o aceite do R-11 para o modo legado? E o setup check e o aviso de interface são exigidos antes da v0.1-alpha ou podem ficar para etapa posterior?"

## 6. Pendências e decisões que cabem ao usuário

Origem entre parênteses. Itens 1 a 13 vêm dos relatórios 1.9 e 1.10; o item 14 é do ADR-004; os demais estão nos "não corrigidos" ou no "não consta".

1. **Recriar × bloquear a exclusão de grupos `bimcde-*`** (1.9, decisão 1). Hoje o reparo recria o grupo e o share. A alternativa é bloquear com `BeforeGroupDeletedEvent`, o que muda o comportamento previsto no plano.
2. **2FA fora do setup check** (1.9, decisão 2). O 2FA não se aplica a app passwords. Escolher entre um item informativo ou nenhum.
3. **`migrate-legacy` não leva o flag sensível** (1.9, não corrigido).
4. **Link em pasta-mãe da montagem do membro** (1.9, ponto incerto). O teste estava previsto para a instância descartável da 1.10, mas o relatório 1.10 não o registra.
5. **Cópias nas lixeiras pessoais dos membros** (1.10, decisão 1). O core guarda uma cópia na lixeira de quem excluiu. Opções: aceitar, vetar a restauração pelo próprio membro ou limpar periodicamente.
6. **Papéis `lead` e `appointing` verem a lixeira de todas as equipes** (1.10, decisão 2). Hoje só o administrador da obra vê todo o WIP.
7. **Veto de exclusão em massa** de pastas com mais de N itens (1.10, adiado).
8. **Veto de mover item do WIP para fora do compartilhamento** (1.10, adiado; risco 2 do 1.10).
9. **Teste destrutivo na própria conta `cde`** em instância descartável (1.10). Precisa de autorização explícita do usuário.
10. **Política de retenção de versões e de lixeira** (1.10, decisão 3). A recomendação registrada é `90, 365` para a lixeira; confirmar a política de versões.
11. **Índices pendentes para a etapa 7.1:** `members(principal_type, principal_id)`, se o listener de grupos pesar (1.3), e índice único em `bimcde_acl_rules (project_id, role, team_id, path)`, contra gravação duplicada em PUTs simultâneos (1.7).
12. **Registros da auditoria e listagem de compartilhamentos** (1.9, não corrigidos): `group.external_change` aparece como erro ao excluir uma conta; `project:sensitive` não cobre Teams, Talk, Deck e links em pastas ancestrais.
13. **User retention** (1.9, pendência 3). O app não estava instalado no ambiente de dev, e a verificação não consta no 1.10.
14. **Aceite do ADR-004** pelo usuário: **dado em 2026-12-05** ("aceito todas as sugestões").

## 7. Revisão N3 de fim de fase

Resultado: ver `docs/research/review-fase-1.md`. Parecer: apto para a v0.1-alpha sob condições. 0 críticos, 0 altos, 2 médios, 7 baixos, 7 informativos. M1 (dono de obra legada sem proteção de exclusão) e B5 (CSV) foram corrigidos; M2 (regra restritiva da máscara contornada ao renomear a pasta acima) foi corrigido no `PathRuleResolver` (testes unitário e de servidor); os demais baixos e informativos estão tratados na seção 6 do relatório da revisão

## 8. Pré-requisitos da tag v0.1-alpha

O PLANO (etapa 1.10) diz que a release v0.1-alpha só sai depois da conclusão da 1.10. Itens conforme o PLANO e os relatórios:

- [ ] **Revisão N3 incorporada** ao fim da fase. Pendente: `docs/research/review-fase-1.md` em elaboração. A revisão da 1.10 existe (`docs/research/review-1.10.md`), mas não substitui a da fase.
- [x] **Aceite de R-01 e R-02 pelo usuário.** Dado em 2026-12-05 (R-11 e a retenção `90, 365` também).
- [x] **Aceite do pré-requisito de backup pelo usuário** (2026-12-05). O teste de restauração é do operador, em produção; `bimcde:backup:mark-verified` registra. Nota anterior: o comando `bimcde:backup:mark-verified` existe, mas nenhum relatório registra a execução do teste.
- [ ] **`make appstore` gera o tarball.** Pendente: não consta nos relatórios.
- [ ] **Instalação limpa numa instância NC 35 recém-resetada** (`dev/reset.sh`). Pendente: não consta nos relatórios.
- [ ] **`docs/admin-guide` em pt e en** com instalação, conta de serviço, criar obra, importar legado e papéis. Parcial: o relatório 1.10 cita `conta-dona.md` e `occ.md` em pt_BR. Não consta versão en nem os capítulos de instalação, criação de obra, importação legada e papéis.
- [ ] **Trava da 1.10 testada na instância descartável** com a conta `cde`, pelas três vias. Pendente: depende da autorização do usuário (seção 6, item 9).
- [ ] **Roteiro de demonstração da fase** com capturas em en e pt (PLANO, seção V). Parcial: capturas existem para 1.7 e 1.8, mas só a lista está em en. Não consta roteiro consolidado.
- [ ] **CHANGELOG organizado para a tag.** Pendente: `[0.0.4]` está datado, mas as entradas das etapas 1.7 a 1.9 estão em `[Unreleased]`, e a tag `v0.1-alpha` não consta (ver seção 9).

## 9. Inconsistências e pontos incertos entre os relatórios

1. **Contagem da suíte server na 1.10.** O total de 78 testes e 976 asserções é da execução completa feita antes das correções da revisão N3. O relatório marca o total como "(completa)", mas a reexecução posterior cobre só dois arquivos.
2. **Soma de testes na 1.10.** `AccountDeletionLockTest` tem 5 testes e `ProjectTrashTest` tem 7, somando 12 (111 asserções), como diz o relatório. A divergência anterior era um erro de redação já corrigido no relatório 1.10.
3. **Vitest na 1.10.** A linha de `TrashTab.spec.ts` diz "reexecutar"; a execução final não está registrada.
4. **Playwright.** O 1.8 diz "e2e total ✅ 10 testes", mas os relatórios detalham 7 (4 do 1.7 e 3 do 1.8). Os três restantes não estão identificados.
5. **Suíte server na 1.8 e na 1.9.** O 1.8 remete a "ver CI do PR" e o 1.9 a "execução completa final: ver CI do PR". Nenhum relatório registra a execução final local nem o número do PR.
6. **Etapa 1.4.** Um só arquivo com duas partes. A parte 1 registra 21 testes; depois da parte 2, o total é 24. A parte 2 está num PR separado, sem número registrado.
7. **Psalm.** A 1.2 diz que o PHP local 8.3.6 é recusado pelo Psalm 6, enquanto a 1.6 registra Psalm local aprovado com stubs. Da 1.1 à 1.5, o Psalm aparece como "ver CI".
8. **Versões do app.** Os relatórios 1.1 a 1.5 registram a versão 0.0.2; o 1.9 registra 0.0.3 para o job de revogação; o CHANGELOG tem `[0.0.4]` como versão lançada, com apenas a 1.10 dentro, e 1.7 a 1.9 em `[Unreleased]`. A ordem de versões no CHANGELOG não segue o Keep a Changelog.
9. **Pendências declaradas para a 1.10.** O 1.9 deixou para a 1.10 a verificação de User retention e o teste do link em pasta-mãe. O relatório 1.10 não registra nenhum dos dois.
10. **Setup check do R-11.** O 1.6 e o ADR-001 citam o setup check do R-11 como "1.9", mas o relatório 1.9 não o lista.
11. **Testes destrutivos.** O PLANO (1.10) pede a exclusão da conta `cde` pela interface, pela OCS e pelo `occ`, em instância descartável. O relatório 1.10 usa contas protegidas descartáveis e afirma que o código é o mesmo. A equivalência não é comprovada, e a execução na `cde` depende de autorização.
12. **Aceite do ADR-004.** Foi aceito pelo agente sob autorização geral, enquanto o ADR-001 foi aprovado pelo usuário com o risco R-11 explícito. Vale confirmar que o aceite cobre o ADR-004.
13. **Mensagens de limpeza.** O 1.3 registra que as pastas de teste vão para a lixeira da conta `cde`. Isso é um fato do relatório, não verificado nesta consolidação.
