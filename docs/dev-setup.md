# Ambiente de desenvolvimento

> Documento vivo. A instância Nextcloud de desenvolvimento é criada na etapa 0.2.

## Clone e hooks
```bash
git clone https://github.com/hasgbr/nextcloud-bim-cde
```
```bash
cd nextcloud-bim-cde && dev/install-hooks.sh
```

O hook de pre-commit:
1. bloqueia termos proibidos listados em `~/.config/bimcde/forbidden.txt` (arquivo **local, fora do repositório**: um termo por linha, linhas com `#` são comentários);
2. roda `gitleaks protect --staged` se o `gitleaks` estiver instalado (o CI roda sempre);
3. bloqueia PDFs fora de `tests/fixtures/` e arquivos maiores que 5 MB.

## Instância Nextcloud (etapa 0.2)

Instalação **nativa** (o Docker não roda neste container): Apache 2.4 + mod_php 8.3, PostgreSQL 16, Redis (locking) e APCu (cache local).

| Item | Valor |
|---|---|
| Versão | Nextcloud 35.0.3 (variável `NC_VERSION`) |
| URL | http://localhost:8080 |
| Código | `/var/www/nextcloud` |
| Dados | `/var/www/nc-data` |
| App | symlink `custom_apps/bimcde → <este repositório>` |
| Credenciais | `~/.nc-dev-credentials` (gerado, `chmod 600`, **fora do git**) |
| E-mails de teste | SMTP 127.0.0.1:1025 → Mailpit (http://localhost:8025) se puder ser baixado; senão `dev/tools/smtp-sink.py`, que grava `.eml` em `/opt/bimcde-dev/mail` (ler com `dev/tools/mail.py list`) |
| PHP | 8.3.6 na VM. O NC 35 aceita 8.3–8.5 e marca o 8.3 como obsoleto (aviso esperado) |
| Cron | `dev/cron-loop.sh` (a cada 5 min), iniciado pelo `dev/start.sh` |

### Scripts
| Script | Uso |
|---|---|
| `sudo dev/setup-nextcloud.sh` | instala ou reconfigura tudo (idempotente) |
| `sudo dev/start.sh` | sobe os serviços depois que o container reinicia |
| `dev/occ <comando>` | roda o `occ` como `www-data` (nunca como root) |
| `dev/logs.sh [app]` | acompanha o `nextcloud.log` formatado |
| `sudo dev/reset.sh --yes` | **apaga** banco e dados e reinstala |

### Avisos esperados em `dev/occ setupchecks`
Aceitáveis no ambiente de dev: *Debug mode*, *App directories owner* (o symlink do app pertence ao root), *PHP version* (8.3 obsoleto no NC 35), *HTTP headers* (sem HTTPS). Qualquer outro aviso deve ser investigado.

### Quando o container é reciclado
O ambiente cloud é efêmero. Se `/var/www/nextcloud` não existir, rode `dev/setup-nextcloud.sh` de novo. Os dados de dev são descartáveis; o código está no git.

### Verificação rápida
```bash
curl -s http://localhost:8080/status.php | jq .
```
```bash
dev/occ status
```

## Dados de teste (etapa 0.3)

```bash
sudo dev/seed.sh          # idempotente; requer a instância no ar (dev/start.sh)
```

### Contas
Senha de todas: `DEV_USER_PASS` em `~/.nc-dev-credentials`. E-mail `<uid>@example.test`.

| uid | Papel previsto | Idioma | Grupo `legado-todos` |
|---|---|---|---|
| `cde` | conta de serviço (dona dos arquivos das obras) | pt_BR | — (dona) |
| `gestor1` | Administrador do CDE | pt_BR | ✔ |
| `contratante1` | parte requerente | en | ✔ |
| `coord1` | parte fornecedora líder | pt_BR | ✔ |
| `arq_lider`, `arq1` | equipe ARQ (líder, membro) | en | ✔ |
| `est_lider` / `est1` | equipe EST | pt_BR / en | ✔ |
| `ele_lider` / `ele1` | equipe ELE | en / pt_BR | ✔ |
| `hid1` | equipe HID | pt_BR | ✔ |
| `leitor1` | leitor | en | — |
| `externo1` | sem obra | pt_BR | — |

Com `admin`, `occ user:list` mostra 14 contas. Os e-mails de boas-vindas são capturados pelo receptor SMTP de dev (`dev/tools/mail.py list`).

### Obra legada (imita uma pasta de obra comum, sem permissões por disciplina)
`cde:/Obras/Obra Legada/{ARQ/{Pranchas},EST,ELE,HID}` com as fixtures, compartilhada com o grupo `legado-todos` com permissão **15** (ler/editar/criar/excluir, sem reshare). Os membros a veem como `/Obra Legada`. Hoje `ele1` pode editar `ARQ/`: é a situação que o app vai resolver (camadas 1/2).

### Fixtures (`tests/fixtures/`)
Geradas por `dev/tools/gen-fixtures.py` (determinístico; CC0-1.0; ver `tests/fixtures/SOURCES.md`). Para regenerar:

```bash
python3 -m venv /opt/bimcde-dev/venv && /opt/bimcde-dev/venv/bin/pip install ifcopenshell reportlab
/opt/bimcde-dev/venv/bin/python dev/tools/gen-fixtures.py
```

Arquivos grandes (> 5 MB) nunca entram no git: vão em `tests/fixtures/large/` (ignorado).

## Build e app (etapa 0.5)

```bash
COMPOSER_ALLOW_SUPERUSER=1 composer install      # ferramentas PHP de dev
npx -y npm@11 ci                                 # npm 11 obrigatório (o npm 10 falha nas peers)
npm run build                                    # gera js/ e css/
dev/occ app:enable bimcde                        # o app já está ligado por symlink em custom_apps/
set -a; source ~/.nc-dev-credentials; set +a     # exporta DEV_USER_PASS
npx playwright test --trace off                  # e2e contra http://localhost:8080
```

## Traduções (etapa 0.7)

Strings-fonte em **inglês**; termos conforme `docs/glossario.md`. Fluxo (ADR-002):

```bash
npm run l10n            # extrai (.pot), sincroniza translationfiles/pt_BR/bimcde.po e compila l10n/
# editar translationfiles/pt_BR/bimcde.po (msgstr vazios)
npm run l10n:compile    # gera l10n/pt_BR.js e .json
npm run l10n:check      # o mesmo do CI
```

Regras:
- `t('bimcde', 'texto literal')` e `n('bimcde', '%n item', '%n itens', count)` no front;
- `$this->l->t('texto literal', [params])` no PHP;
- placeholders `{nome}`, nunca concatenar.

## Testes PHP com o servidor carregado (etapa 1.1)
- `tests/Server/`: PHPUnit com o Nextcloud carregado (`tests/bootstrap-server.php` faz `require lib/base.php`) e o banco real. Serve para mappers e serviços que dependem de APIs do NC.
- Rodar como root (o script troca para `www-data`): `dev/tools/test-server.sh` ou `composer run test:server`.
- Os testes criam dados com código aleatório e apagam tudo no `tearDown`.
- Testes que também falam WebDAV (ex.: `ProjectCreationTest`) usam as senhas do seed: o script carrega `$CRED_FILE` (padrão `~/.nc-dev-credentials`) e repassa as variáveis ao `www-data`. Sem elas, esses testes são pulados.
- Mudou a migration ou a versão do app? Rode `dev/occ upgrade` antes.

## Cobertura (etapa 1.2)
- `composer run test:coverage`: roda a suíte unitária com cobertura e exige **≥ 90% de linhas** nas classes críticas listadas em `dev/tools/coverage-check.py` (autorização e permissões). Relatório em `build/coverage/clover.xml`.
- Precisa da extensão `pcov` (`apt-get install php8.3-pcov`; no CI, `setup-php` com `coverage: pcov`). O script passa `-d pcov.directory=lib`: sem isso o pcov escolhe `src/` (o front) e mede 0%.

## Como publicar uma release (com o pacote instalável)
1. Atualize `appinfo/info.xml` (versão) e o `CHANGELOG.md`, e faça o merge na `main` com o Integration verde.
2. No GitHub: **Releases › Draft a new release**, crie a tag no padrão `vX.Y-alpha` (como `v0.1-alpha`) sobre a `main` e publique (marque *pre-release* nas alfas).
3. Publicar dispara o workflow **Release package** (`.github/workflows/release.yml`): compila, monta `build/appstore/bimcde-<versão>.tar.gz` mais o `.sha256`, confere que o pacote não leva testes, docs, `dev/` nem segredos e **anexa os dois arquivos à release**.
4. Para uma tag que já existe (ou se o workflow falhar), rode **Actions › Release package › Run workflow** informando a tag.
5. Localmente, `make appstore` gera o mesmo pacote em `build/appstore/`. A assinatura para a App Store é a etapa 7.5.

## CI (etapa 0.8)
- `privacy.yml`, `lint.yml`, `unit.yml` e `integration.yml`, em `.github/workflows/`.
- O `integration.yml` usa **os mesmos scripts** do ambiente de dev: `sudo CI=1 dev/setup-nextcloud.sh` (sem Mailpit, cliente de sync e imagick), depois `dev/occ config:app:set bimcde auto_provision --value=0` e `dev/occ app:enable bimcde` (o seed cria a conta `cde` com senha conhecida; sem isso o app cria uma `cde` protegida, sem senha), `dev/seed.sh`, `composer test:integration` e `npx playwright test`. As credenciais geradas vão para `$CRED_FILE` e são mascaradas no log.
- Ele usa o PHP do sistema, não o `setup-php`, porque o `mod_php` do Apache e o CLI precisam ser a mesma versão.
- **Quando cada um roda:** `privacy`, `lint` e `unit` em todo PR (~3 min). O `integration` (cinco jobs em paralelo, cada um com instalação limpa: suíte server em 3 partes por tempo medido, `dev/tools/server-shard.php`, e o e2e em 2 jobs, o primeiro com o teste destrutivo da conta dona; ~15 a 20 min no total) **não roda em PRs**: roda depois do merge na `main`, em toda tag `v*` e sob demanda (aba Actions → Integration → *Run workflow*). Antes do merge, a suíte server (`dev/tools/test-server.sh`, a mesma do CI), o e2e e o que a etapa tocar são rodados no ambiente de desenvolvimento e registrados em `docs/test-reports/`. Sem ambiente de desenvolvimento com Nextcloud (ex.: sessão na nuvem), use a **rodada rápida**: *Run workflow* com `server_filter` = classes afetadas (ex.: `ProjectCreationTest|PermissionsApiTest`), que roda só esses testes de servidor em poucos minutos; depois, a suíte completa.
- **Teste destrutivo local (opcional):** `dev/tools/test-cde-deletion.sh` recusa rodar sem `CI=1` ou `BIMCDE_DISPOSABLE=1`. Para rodar aqui, use uma instância recém-criada (`dev/reset.sh --yes` e `dev/seed.sh`), exporte `BIMCDE_DISPOSABLE=1`, `NC_URL`, `ADMIN_PASS` e `DEV_USER_PASS` (de `~/.nc-dev-credentials`) e rode como root. O teste exclui a conta `cde` de verdade; recrie a instância depois (`dev/reset.sh --yes`, `dev/seed.sh`).

## Schemas oficiais da BCF-API (teste de contrato)

`dev/tools/fetch-bcf-schemas.sh` baixa os JSON Schemas da BCF-API 3.0 (buildingSMART, CC BY-ND 4.0) para `tests/contract/schemas/` (ignorado pelo git) e confere o sha256 contra `tests/contract/schemas.sha256`. Sem eles, `BcfContractTest` é pulado localmente; no CI o passo de download roda antes da suíte do servidor. Para atualizar o commit fixado: edite `COMMIT` no script e rode com `--update-manifest`.

## Massa sintética para medir desempenho (etapa 7.1)

`dev/tools/load-synthetic.sh` carrega, direto no banco, 50 obras, 5.000 contêineres, 10.000 apontamentos e 20.000 comentários fictícios (códigos `PERF*`, autores `perf-*`). Só roda com `BIMCDE_DISPOSABLE=1` (ou `CI=1`), pois escreve nas tabelas do app:

```bash
export BIMCDE_DISPOSABLE=1 PERF_USER=gestor1   # PERF_USER: administrador das obras sintéticas (opcional)
dev/tools/load-synthetic.sh load [obras] [contêineres] [apontamentos]
dev/tools/load-synthetic.sh status
dev/tools/load-synthetic.sh clean
```

Para medir por HTTP use uma senha de aplicativo (`occ user:auth-tokens:add <uid>`; apague depois) e compare sempre com um endpoint de baseline (`ocs/v2.php/cloud/user`): com senha de login o hash domina o tempo. Resultados e `EXPLAIN` em `docs/test-reports/7.1.md`.
