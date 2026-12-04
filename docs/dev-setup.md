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

## Instância Nextcloud
_A preencher na etapa 0.2._

## Dados de teste
_A preencher na etapa 0.3._
