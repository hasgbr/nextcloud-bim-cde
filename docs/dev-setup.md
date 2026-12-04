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

## Dados de teste
_A preencher na etapa 0.3._
