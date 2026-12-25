# Guia de estilo da interface

Objetivo: o app parecer parte do Nextcloud (claro, escuro e temas), sem CSS que reimplemente o que o
Nextcloud já oferece. Vale para `src/` (views, componentes, aba do Files) e para o visualizador.

## Regras

1. **Componentes primeiro.** Use `@nextcloud/vue` (`NcButton`, `NcTextField`, `NcTextArea`, `NcSelect`,
   `NcCheckboxRadioSwitch`, `NcNoteCard`, `NcDialog`, `NcEmptyContent`, `NcSettingsSection`…). Elementos
   nativos (`select`, `textarea`, `input` de data) só quando o componente não serve, sempre dentro de
   `<label class="bimcde-field">` (rótulo acima do campo).
2. **Campo de arquivo:** `<input type="file" class="bimcde-file">` (botão no estilo do Nextcloud).
3. **Cores só por variável de tema:** `--color-main-text`, `--color-text-maxcontrast`, `--color-border`,
   `--color-primary-element*`, `--color-background-*`, `--color-error-text`… Nada de `#hex`/`rgb()`.
   Exceção documentada (ex.: papel branco do PDF): marque a linha com `ui-style: allow` e o motivo.
4. **Espaços e formas por variável:** `--default-grid-baseline`, `--default-clickable-area`,
   `--border-radius-element`, `--border-radius-large`. Evite `px` soltos para espaçamento.
5. **Botões lado a lado** ficam num contêiner com espaço: `bimcde-form__actions`, `bimcde-wizard__nav`
   ou um `display: flex; gap`. Em células de tabela, `.bimcde-table td > .button-vue` já tem margem.
6. **Campos de formulário** não precisam da largura da página: `.bimcde-form` limita filhos a 480 px
   (tabelas, avisos e textos longos ocupam a linha toda).
7. **Toda classe `bimcde-*` usada num template precisa de CSS** (global em `src/App.vue` ou no `<style>`
   do componente). Classe só estrutural, sem CSS de propósito, entra na lista `HOOKS` da checagem.
8. **Teste nos dois temas** (claro e escuro) antes de abrir o PR de interface. Anexe um print de cada.

## Estilos globais (em `src/App.vue`)

`.bimcde-page`, `.bimcde-table`, `.bimcde-form`, `.bimcde-field` (+ `--compact`), `.bimcde-file`,
`.bimcde-muted`, grupos de botões. Reaproveite antes de criar classe nova.

## Salvaguardas automáticas

`npm run lint` (e o job `js` do workflow Lint) executa `dev/tools/check-ui-style.mjs`, que falha se:

- uma classe `bimcde-*` do template não tem CSS (foi o que deixou `.bimcde-field` sem estilo);
- há cor fixa em CSS/SCSS/`<style>` sem `ui-style: allow`;
- há `<input type="file">` sem a classe `bimcde-file`;
- uma página PHP faz `Util::addScript` de um pacote sem o `Util::addStyle` do mesmo pacote (a página de
  Administração ficou sem estilo por isso).

Rodar sozinho: `npm run lint:style`.

## Exceções aceitas

- Matriz da aba **Permissões** (`PermissionsTab.vue`, ADR-011): cada célula editável é um `select` nativo
  sem `<label>` visível, com `aria-label` ("Permissão de <papel> em <área>"). Um `NcSelect` ou um rótulo
  por célula não cabem numa tabela de 6 × 7 células.

## Pendências conhecidas

- `select`, `textarea` e `input` de data nativos ainda existem em várias views (estilizados pelo CSS global
  do Nextcloud); migrar para `NcSelect`/`NcTextArea`/`NcDateTimePickerNative` exige ajustar os testes e2e.
- Visualizador (`src/viewer/`): interface em DOM manual; alinhar botões e campos às variáveis do Nextcloud
  e tratar o modo escuro nas miniaturas de PDF.
