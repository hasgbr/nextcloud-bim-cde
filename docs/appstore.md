# Publicação na App Store do Nextcloud

Etapa 7.5. Este documento diz **o que já está pronto**, **o que só o dono do app pode fazer** (chave, certificado, conta na loja) e **como assinar e enviar** cada versão. Os passos oficiais estão em [Code signing](https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/code_signing.html) e em [Publishing Apps on the App Store](https://nextcloudappstore.readthedocs.io/en/latest/developer.html).

> **A chave privada nunca entra no repositório, no CI nem numa sessão de agente.** Gere e guarde-a só na máquina de quem publica (`~/.nextcloud/certificates/bimcde.key`, permissão 600). Se vazar, peça a revogação no repositório de certificados.

## 1. O que já está pronto

| Exigência da loja | Situação |
|---|---|
| Licença AGPL-3.0-or-later (ou compatível) | ✅ `LICENSE` e `<licence>` no `info.xml` |
| O nome do app não contém "Nextcloud" | ✅ nome **BIM CDE** (en) e **CDE BIM** (pt-br); o `README` e o nome do repositório têm "Nextcloud", o nome publicado do app não |
| `info.xml` válido no esquema oficial | ✅ `xmllint --noout --schema https://apps.nextcloud.com/schema/apps/info.xsd appinfo/info.xml` (conferido na 7.5): `id`, nomes e descrições pt/en, categorias, `bugs`, `repository`, `website`, `documentation`, três `screenshot` |
| Compatível com a **última versão do Nextcloud + 1**, no máximo | ✅ `min-version`/`max-version` = 35 (a 35 é a última; a 36 ainda não saiu, ver [`compatibility.md`](compatibility.md)) |
| Só API pública do Nextcloud | ✅ a única exceção (a máscara de storage) está isolada em `lib/Storage/` e conferida por `dev/tools/check-private-api.sh`; ADR-001 e risco R-11 |
| Arquivo `tar.gz` com **uma** pasta de topo em minúsculas | ✅ `make appstore` gera `build/appstore/bimcde-<versão>.tar.gz` (pasta `bimcde`), só o que o app precisa em produção (5,3 MB; sem testes, `dev/`, fontes, credenciais) |
| `SECURITY.md` com o contato para falhas | ✅ [`SECURITY.md`](../SECURITY.md) (veja a pendência 2 abaixo) |
| Não enviar dados de usuários a terceiros | ✅ nenhuma chamada de rede para fora: o visualizador carrega WASM e *workers* do próprio app (CSP restrita à página do viewer) |
| Atualizações e *downgrades* tratados | ✅ migrations imutáveis; matriz de atualização v0.2–v0.5 no CI (`docs/test-reports/7.3.md`) |
| Limpeza na desinstalação | ⚠️ **de propósito não apaga dados** (obras, revisões e auditoria são o registro de conformidade). O que sobra está descrito em [`admin-guide/pt_BR/instalacao.md`](admin-guide/pt_BR/instalacao.md#6-desinstalar). Se o revisor da loja exigir a limpeza, a alternativa é um passo `<uninstall>` opcional e protegido por confirmação; é uma decisão de produto, não técnica |
| Ferramenta de assinatura | ✅ [`dev/tools/sign-package.sh`](../dev/tools/sign-package.sh), testado aqui com um par de chaves descartável (grava `appinfo/signature.json`, valida o CN e a correspondência entre chave e certificado) |

### 1.1 Regras do pacote conferidas no código da loja

Além da documentação, conferi o código do importador da loja ([`nextcloud/appstore`](https://github.com/nextcloud/appstore), `api/v1/release/parser.py` e `settings/base.py`) e rodei as mesmas regras sobre o pacote `bimcde-0.5.0.tar.gz`:

| Regra da loja | Como foi conferida | Resultado |
|---|---|---|
| Uma só pasta de topo, em minúsculas (`^[a-z]+[a-z0-9_]*`) | lista do `tar` | ✅ só `bimcde` |
| Nenhuma pasta `.git` no arquivo | lista do `tar` | ✅ nenhuma |
| `appinfo/info.xml` e `CHANGELOG.md` na pasta do app, cada um com até 1 MiB | tamanho dos arquivos | ✅ 6 KB e 40 KB |
| Arquivo baixado com até 30 MiB | tamanho do pacote | ✅ 5,3 MB |
| Changelog da versão lido de `CHANGELOG.md` por `^## [v]X.Y[.Z]` (colchetes aceitos, como em `## [0.5.0] - data`) | mesma expressão regular aplicada ao nosso arquivo | ✅ 0.5.0 encontrada |
| Versão **com sufixo** (`-beta.1`) ou *nightly* usa o bloco `## [Unreleased]` como changelog | idem | ✅ o bloco existe; **mantenha-o preenchido** ao publicar um pré-lançamento |

Não conferi a interface web da loja (botões e campos): ela exige login, e os nomes *Register app* e *Upload app release* acima são os da documentação.

## 2. Pendências que só o dono do repositório resolve

1. **Chave e certificado** (passo 3.1 a 3.3 abaixo): exigem a sua conta no GitHub e a sua máquina.
2. **Ligar o relato privado de vulnerabilidades** no GitHub: *Settings → Advanced Security → Private vulnerability reporting* (hoje está **desativado**; o `SECURITY.md` funciona sem ele, mas o canal privado é o recomendado).
3. **Conta em apps.nextcloud.com** (login) e o registro do app (passo 3.4).
4. **Decidir a versão do primeiro envio.** Pré-lançamentos usam sufixo (`0.5.1-beta.1`, ver [Release process](https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/release_process.html)): o servidor só os instala se o canal de atualização for *beta*. O pacote `0.5.0` da release do GitHub não tem assinatura; o `0.5.1` (ou `0.6.0`) é o candidato natural.
5. **O nome do produto** aparece como "BIM CDE" (en) e "CDE BIM" (pt-br) no `info.xml` e na interface; o `README` usa "Nextcloud BIM CDE". Se quiser um nome único na loja, é a hora (o `id` `bimcde` não muda depois de publicado).

## 3. Passo a passo (feito por quem publica)

### 3.1 Gerar a chave privada e o pedido de certificado

```bash
mkdir -p ~/.nextcloud/certificates && cd ~/.nextcloud/certificates
openssl req -nodes -newkey rsa:4096 -keyout bimcde.key -out bimcde.csr -subj "/CN=bimcde"
chmod 600 bimcde.key
```

### 3.2 Pedir o certificado

Abra um *pull request* em [nextcloud/app-certificate-requests](https://github.com/nextcloud/app-certificate-requests) com o conteúdo de `bimcde.csr` (pasta `bimcde/`) e o link deste repositório público. Deixe o seu e-mail visível no perfil do GitHub: a equipe pode pedir mais informações para confirmar que você é o dono do app.

### 3.3 Guardar o certificado assinado

Quando a equipe responder com o certificado, salve-o como `~/.nextcloud/certificates/bimcde.crt`, sem espaços sobrando no começo e no fim. Certificados **expiram**: renove antes do vencimento (a mesma chave é reaproveitada e as versões já publicadas continuam válidas).

### 3.4 Registrar o app na loja

Em apps.nextcloud.com, com a sua conta: *Register app*. A página pede o conteúdo de `bimcde.crt` e uma assinatura do identificador do app:

```bash
echo -n "bimcde" | openssl dgst -sha512 -sign ~/.nextcloud/certificates/bimcde.key | openssl base64
```

### 3.5 Gerar, assinar e publicar cada versão

1. Atualize a versão em `appinfo/info.xml` e o `CHANGELOG.md`, faça o merge e confira o CI verde (Lint, Unit, Privacy, Integration e Upgrade).
2. Gere o pacote: `make appstore` → `build/appstore/bimcde-<versão>.tar.gz`. O workflow **Release package** gera o mesmo pacote para a tag; o que vai para a loja, porém, é o pacote **assinado**.
3. Assine, **na sua máquina**, com um Nextcloud 35 que tenha o `occ` (qualquer instalação serve):

   ```bash
   OCC="sudo -u www-data php /var/www/nextcloud/occ" OCC_AS_OTHER_USER=1 \
     dev/tools/sign-package.sh build/appstore/bimcde-<versão>.tar.gz \
     ~/.nextcloud/certificates/bimcde.key ~/.nextcloud/certificates/bimcde.crt \
     build/appstore/bimcde-<versão>-signed.tar.gz
   ```

   (Se o `occ` roda como o seu próprio usuário, use só `OCC="php /caminho/occ"` e omita `OCC_AS_OTHER_USER`.) Qualquer alteração no conteúdo depois disso exige assinar de novo.
4. Crie a tag e a *release* pela interface do GitHub (o workflow **Release package** anexa o pacote **não assinado**, para quem instala à mão) e anexe também o arquivo **assinado** (`…-signed.tar.gz` e o `.sha256`). Só o assinado vai para a loja. O link de download tem a forma `https://github.com/hasgbr/nextcloud-bim-cde/releases/download/<tag>/bimcde-<versão>-signed.tar.gz`.
5. Gere a assinatura do arquivo e envie a versão na loja (*Upload app release*):

   ```bash
   openssl dgst -sha512 -sign ~/.nextcloud/certificates/bimcde.key bimcde-<versão>-signed.tar.gz | openssl base64
   ```

   A página pede o **link de download** e essa **assinatura**. A loja baixa o arquivo, confere a assinatura, lê o `info.xml` e cria a versão. Não marque *nightly* para uma versão de teste: use o sufixo de pré-lançamento.

#### Publicar pela linha de comando (`gh`)

Em vez da interface do GitHub, use o [GitHub CLI](https://cli.github.com/) na sua máquina (no WSL: `sudo apt install gh` e `gh auth login`). A ordem importa, porque o pacote que você assina é o que o workflow **Release package** gera a partir da tag:

```bash
# 1. cria a tag e a release como PRÉ-LANÇAMENTO (a versão tem sufixo: 0.5.1-beta.1)
gh release create v0.5.1-beta.1 --repo hasgbr/nextcloud-bim-cde --target main --prerelease \
  --title "v0.5.1-beta.1" --notes "Primeira versão enviada à App Store (beta). Veja o CHANGELOG."
# 2. espere o workflow Release package anexar bimcde-0.5.1-beta.1.tar.gz (cerca de 3 minutos)
gh release view v0.5.1-beta.1 --repo hasgbr/nextcloud-bim-cde --json assets --jq '.assets[].name'
# 3. baixe o pacote não assinado, confira o sha256 e assine (passo 3.5, item 3)
gh release download v0.5.1-beta.1 --repo hasgbr/nextcloud-bim-cde --pattern 'bimcde-0.5.1-beta.1.tar.gz*'
# 4. anexe o pacote ASSINADO à mesma release
gh release upload v0.5.1-beta.1 bimcde-0.5.1-beta.1-signed.tar.gz --repo hasgbr/nextcloud-bim-cde
```

O link de download para a loja é `https://github.com/hasgbr/nextcloud-bim-cde/releases/download/v0.5.1-beta.1/bimcde-0.5.1-beta.1-signed.tar.gz`. Versões com sufixo usam o bloco `## [Unreleased]` do `CHANGELOG.md` como texto da versão na loja (seção 1.1).

> **Regra de trabalho:** todo release termina com o envio à loja (item 5 acima); não se instala uma versão em produção sem que ela também tenha sido enviada.

### 3.6 Conferir a instalação pela loja

Numa instância Nextcloud 35 limpa: *Apps → CDE BIM → Instalar* (ou `occ app:install bimcde`), ative e confira `occ integrity:check-app bimcde` (sem erros), a criação automática da conta de serviço e a lista de [`qa-manual.md`](qa-manual.md) (blocos A e B). Esse teste só é possível depois da primeira publicação.

## 4. Depois do primeiro envio

- Cada versão nova repete o passo 3.5. Uma versão **assinada uma vez precisa ser assinada em todas as seguintes**, ou a loja recusa a atualização.
- A automação do envio (assinar e publicar a partir do GitHub Actions) é possível, mas exigiria guardar a chave privada como segredo do repositório; fica fora do escopo por decisão de segurança, e pode ser revista depois (veja [Release Automation](https://docs.nextcloud.com/server/latest/developer_manual/app_publishing_maintenance/release_automation.html)).
- Para o Nextcloud 36: [`compatibility.md`](compatibility.md).
