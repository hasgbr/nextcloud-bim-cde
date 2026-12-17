# Regras de trabalho (desenvolvimento e documentação)

Acordo de trabalho do mantenedor com qualquer agente ou colaborador. Complementa `AGENTS.md`
(protocolo por etapa, privacidade, roteamento de modelos, política de documentação) e `docs/PLANO.md`.
Em caso de divergência, o plano prevalece; para estas regras, vale o que está aqui.

## 0. Fonte única e sincronia com o harness
Estas regras vivem **só no repositório** (`CLAUDE.md`, `AGENTS.md`, este arquivo e `LESSONS.md`, na `main`). O harness de agentes aponta para elas por referência, sem cópia, e toda sessão as lê antes de trabalhar. Regra nova ou alterada entra por PR nestes arquivos; nada de regra só no chat ou só na memória. Assim repositório e harness não divergem.

## 1. Aprender com os erros
- **Toda falha de CI ou Integration vira uma entrada em `LESSONS.md`** (formato em `AGENTS.md` §0.4.6), no mesmo PR da correção.
- Quando possível, a lição vem com uma **checagem rápida** (regra de lint, teste unitário, script em `dev/tools/`) que pegue o mesmo erro antes do CI, e o PR a inclui.
- **Antes de disparar a Integration** (demora cerca de 13 a 17 min, com a suíte server em 3 jobs paralelos e o e2e em 2, e só roda por `workflow_dispatch` ou conforme o cabeçalho de `.github/workflows/integration.yml`):
  1. rode localmente só os testes afetados pela mudança (PHPUnit com `--filter`, `npm run test -- <arquivo>`);
  2. releia as expectativas dos testes novos (valores, textos, ordem, dados de seed) contra o código real;
  3. confira que `composer run lint`, `cs:check`, `psalm`, `npm run lint` e `npm run l10n:check` passam.
- Não repita um disparo de Integration sem ter entendido a falha anterior.

## 2. Pull requests e merge
- Todo trabalho vai por **pull request**; nunca commit direto na `main`.
- **O merge só acontece quando o mantenedor pedir.** Exceção: PRs que só registram pendências em documentação (ex.: `PROGRESS.md`) podem ser mesclados com o CI verde.
- O corpo do PR descreve o que mudou, como foi testado e o que ficou fora.
- Pesquisa obrigatória, ADR para decisão não prevista e o DoD seguem `AGENTS.md` §0.4 e §0.7.

## 3. Comandos entregues ao mantenedor
- Sempre o **comando inteiro**, pronto para colar, nunca só o trecho novo ou a diferença.
- **Caminhos completos e sem variáveis** de shell (nada de `$VAR` que ele precise preencher); se um valor é dele, diga qual e onde achar.
- Um bloco por passo, na ordem de execução.

## 4. Interface
- Toda mudança visual segue `docs/ui-style.md` (componentes `@nextcloud/vue`, variáveis de tema, sem cor fixa); `npm run lint` roda a checagem de estilo.
- Teste em **modo claro e escuro** antes de pedir revisão.

## 5. Instalação em servidor com PHP-FPM
- Depois de copiar ou atualizar arquivos do app em um servidor com PHP-FPM, **reinicie o serviço PHP-FPM** antes de ativar o app (o OPcache pode manter código antigo; ver `docs/runbook.md` e o roteiro A16 de `docs/qa-manual.md`).
- Faça a instalação com o modo de manutenção ligado e confira o log do FPM depois.

## 5b. Release
- **Todo release segue o fluxo completo de `docs/appstore.md` (passo 3.5):** release de pré-lançamento no GitHub, pacote assinado anexado e **envio da versão à App Store** (*Upload app release*, com o link do `-signed.tar.gz` e a assinatura do arquivo). O envio à loja é feito pelo mantenedor, que tem a conta; o agente entrega os comandos e o link prontos. A instalação em produção usa o mesmo pacote assinado.

## 6. Dados reais e privacidade (repositório público)
- **Nunca** vão ao Git: arquivos de teste que venham de obras reais, nomes de obras ou clientes, endereços, hosts, caminhos do servidor de produção, credenciais, texto de normas. Use dados fictícios (`OBR1`, `Obra Exemplo`, `@example.test`).
- Amostras reais ficam fora do repositório (pasta compartilhada do projeto); testes usam fixtures sintéticas.
- Os hooks de `dev/install-hooks.sh` são obrigatórios em cada clone; detalhes em `AGENTS.md` §0.5.

## 7. Onde cada coisa vive
| Assunto | Arquivo |
|---|---|
| Protocolo, privacidade, modelos, documentação | `AGENTS.md` |
| Plano completo | `docs/PLANO.md` |
| Estado e pendências | `PROGRESS.md` |
| Lições aprendidas | `LESSONS.md` |
| Estilo de interface | `docs/ui-style.md` |
| Ambiente de dev, CI, releases | `docs/dev-setup.md` |
| Operação e instalação | `docs/runbook.md` |
| Estas regras | `docs/regras-de-trabalho.md` |
