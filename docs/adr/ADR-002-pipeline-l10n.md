# ADR-002 — Pipeline de traduções próprio (`dev/tools/l10n.py`)

- **Status:** aceito (etapa 0.7, 2026-12-04)
- **Nível:** N2

## Contexto
O plano (0.7) previa usar o `translationtool.phar` do repositório `nextcloud/docker-ci` para extrair as strings (`.pot`) e converter `.po` → `l10n/*.js|json`. Mas:
- nesta sessão, baixar e executar binários de releases ou de repositórios não anexados é bloqueado pela política de permissões (LESSONS [0.1], [0.2], [0.6]);
- versionar um `.phar` binário de terceiros num repositório **público** dificulta a auditoria;
- o app não usa Transifex, que é o motivo principal do formato e do fluxo do `translationtool`;
- o requisito do plano inclui uma checagem que o `translationtool` não faz: falhar com tradução faltando ou com argumento não literal.

## Opções consideradas
1. **`translationtool.phar`** baixado no CI: depende de binário externo e não resolve a checagem.
2. **`xgettext` + `msgmerge` (gettext)**: não entende templates Vue; precisaria de pré-processamento.
3. **Script Python próprio, sem dependências** (stdlib).

## Decisão
Opção 3: `dev/tools/l10n.py` com os subcomandos `extract`, `merge`, `compile`, `check` e `all`.
- Reconhece `t('bimcde', '…')` e `n('bimcde', 's', 'p', …)` em TS/JS/Vue, `->t('…')` e `->n('s', 'p', …)` em PHP, e o nome da navegação no `info.xml`.
- Gera `translationfiles/templates/bimcde.pot` (sem datas, determinístico) e `translationfiles/<idioma>/bimcde.po`.
- Compila para o formato do Nextcloud: `OC.L10N.register(…)` / `{"translations", "pluralForm"}`. Plural com a chave `_singular_::_plural_` e o `pluralForm` do pt_BR igual ao do servidor (3 formas).
- `check` (no CI, job `js` do `lint.yml`) falha quando:
  - a chamada tem argumento não literal ou template com `${}`;
  - o `.pot` está desatualizado;
  - falta tradução em algum idioma;
  - `l10n/` não corresponde ao `.po`.

## Consequências
- Sem binários de terceiros; o comportamento é auditável no próprio repositório.
- Formatos compatíveis com gettext: dá para migrar para Transifex ou `translationtool` no futuro sem retrabalho nas traduções.
- Limitações:
  - o extrator usa regex e não entende expressões complexas, como concatenação dentro de `t()` (isso é proibido de qualquer forma);
  - `msgctxt` não é suportado. Se precisar de contexto (ex.: as letras de estado da 5.1), usar chaves explícitas como `state-letter:wip`, conforme o plano, ou estender o script com ADR.
- Novo idioma: criar `translationfiles/<código>/bimcde.po` (copiar o cabeçalho), rodar `npm run l10n` e traduzir.
