# LESSONS — lições aprendidas

Formato de cada entrada:

```
## [n.m] Título curto — AAAA-MM-DD
Contexto: … | Problema: … | Causa raiz: … | Solução: … | Como evitar: … | Arquivos: …
```

## Lições pré-registradas (do plano)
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


## Lições registradas durante a execução

## [0.1] Binários baixados não podem ser instalados no sistema sem aprovação — 2026-12-04
Contexto: instalar o gitleaks em /usr/local/bin para o hook de pre-commit. | Problema: a instalação do binário baixado foi bloqueada pela política de permissões da sessão. | Causa raiz: instalar executáveis baixados fora do projeto exige aprovação explícita do usuário. | Solução: o hook roda o gitleaks só se ele estiver no PATH (senão avisa) e o CI roda o gitleaks de forma obrigatória. | Como evitar: pedir a aprovação do usuário antes de instalar ferramentas de sistema; preferir ferramentas executadas no CI. | Arquivos: dev/hooks/pre-commit, .github/workflows/privacy.yml

## [0.2] Instalação de sistema bloqueada pela política da sessão — 2026-12-04
Contexto: rodar `dev/setup-nextcloud.sh` (apt-get, Apache, PostgreSQL, download do Nextcloud). | Problema: a execução foi negada pelo classificador de permissões da sessão (modo automático). | Causa raiz: ações que instalam software no sistema e sobem serviços exigem aprovação explícita do usuário. | Solução: scripts versionados e documentados, e pedido de autorização ao usuário (regra de permissão ou execução manual). | Como evitar: em ambientes novos, pedir a autorização **antes** de etapas de infraestrutura; considerar salvar o script como setup script do ambiente cloud. | Arquivos: dev/setup-nextcloud.sh, dev/start.sh
