# Compatibilidade e atualização

Este documento diz **com quais versões** o app é testado, **como** a atualização é verificada e **o que fazer** quando sair um Nextcloud novo. Para o procedimento do administrador, veja o guia de instalação e o [runbook](runbook.md).

## Versões suportadas

| Componente | Faixa declarada (`appinfo/info.xml`) | Testado no CI |
|---|---|---|
| Nextcloud | 35 (`min-version="35"`, `max-version="35"`) | 35.0.3 em todo push na `main`; qualquer 35.0.x ou pré-lançamento sob demanda (ver abaixo) |
| PHP | 8.3 a 8.5 | 8.3 (runner e VM de dev) |
| Banco | PostgreSQL, MySQL/MariaDB, SQLite (o que o Nextcloud oferece) | PostgreSQL 16 |

Cada versão major do Nextcloud só é declarada depois de a suíte inteira passar nela. Enquanto isso não acontece, o app **não** diz que a suporta (`max-version`).

## Teste de atualização do app

`dev/tools/test-upgrade.sh <tag>` e o workflow **Upgrade** (`.github/workflows/upgrade.yml`) provam que quem já tem uma versão publicada consegue atualizar sem perder dados:

1. sobe um Nextcloud novo e instala o **pacote publicado** da release (sha256 conferido), nunca o código do repositório;
2. cria dados com a versão antiga: uma obra ISO com membros e equipe, uma obra em modo legado e, a partir da 0.3, um apontamento pela API;
3. troca os arquivos do app pelo código desta revisão e roda `occ upgrade`;
4. confere: versão instalada igual à nova, app habilitado, **nenhuma migration pendente**, as mesmas obras (id, nome e modo), `bimcde:consistency:check`, `bimcde:audit:verify`, `bimcde:integrity:verify`, `bimcde:access:check`, a obra listada pela API, o apontamento ainda lá e um segundo `occ upgrade` que não muda nada.

O script é **destrutivo para o estado do app**: só roda com `CI=1` ou `BIMCDE_DISPOSABLE=1` e recusa uma instância em que o app já foi instalado (uma versão antiga sobre um banco com migrations mais novas não prova nada). A matriz do CI cobre v0.2, v0.3, v0.4 e v0.5; a v0.1-alpha não tem pacote. Localmente: `dev/reset.sh --yes`, `dev/seed.sh` e então `BIMCDE_DISPOSABLE=1 dev/tools/test-upgrade.sh v0.4`.

## Testar uma versão nova do Nextcloud (35.0.x e pré-lançamentos)

Os workflows **Integration** e **Upgrade** aceitam, no disparo manual (*Run workflow*), o campo `nc_version`. Ele vale para `dev/setup-nextcloud.sh`, que baixa também pré-lançamentos (ex.: `35.0.4rc2`) da pasta de pré-lançamentos do servidor de downloads do Nextcloud. Sem o campo, usa 35.0.3.

## Plano para o Nextcloud 36

O NC 36 ainda não foi lançado. Quando o primeiro pré-lançamento sair:

1. **Antes de tudo, não mexa em produção.** Com `max-version="35"`, o Nextcloud 36 **desabilita** o app. Para as obras em modo legado isso significa que a máscara de permissões some e os compartilhamentos voltam a dar edição total ([R-11](PLANO.md), aceito no [ADR-001](adr/ADR-001-mascara-storage.md)). Regra do guia do administrador: **atualize o app antes do Nextcloud**, e migre as obras legadas para a estrutura ISO antes de uma troca de versão major.
2. Rode **Integration** e **Upgrade** com `nc_version` = o pré-lançamento (as duas suítes, inclusive a matriz de permissões da máscara).
3. As mudanças esperadas ficam concentradas em `lib/Storage/` (única parte que usa API privada `OC\`, ver `dev/tools/check-private-api.sh`), nos eventos de compartilhamento, no registro de rotas e na API de frontend do app Files (`@nextcloud/files`).
4. Ajuste o código, suba `max-version` para 36 em `appinfo/info.xml` e publique uma versão que declare **35 e 36** (`min-version="35" max-version="36"`) só depois de ambas passarem.
5. Registre o resultado em `docs/test-reports/` e as lições em `LESSONS.md`.

## Limites conhecidos

- A matriz do CI parte de pacotes da própria linha 0.x. Uma atualização que pule uma versão major futura (1.x → 3.x) deve passar pela versão intermediária; será acrescentada à matriz quando existir.
- O teste de atualização não troca a versão do **Nextcloud** no meio do caminho (app antigo + NC antigo → app novo + NC novo). Isso é coberto por rodar as suítes na versão nova, não pelo `occ upgrade` do servidor.
