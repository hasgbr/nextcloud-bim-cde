# CLAUDE.md

Este projeto segue as regras de [`AGENTS.md`](AGENTS.md), o plano em [`docs/PLANO.md`](docs/PLANO.md) e o
acordo de trabalho em [`docs/regras-de-trabalho.md`](docs/regras-de-trabalho.md).
Leia esses três, além de `PROGRESS.md` e `LESSONS.md`, antes de começar qualquer etapa.

Lembretes críticos:
- O repositório é **público**: nunca commitar dados pessoais, nomes reais de obras/clientes, credenciais, hosts/caminhos de produção, arquivos de teste de obras reais ou texto de normas (ver AGENTS.md §0.5).
- Rode `dev/install-hooks.sh` uma vez por clone para ativar os hooks de privacidade.
- Siga o roteamento de modelos (AGENTS.md §0.6) e escale quando os gatilhos ocorrerem.
- Interface: siga [`docs/ui-style.md`](docs/ui-style.md) (componentes `@nextcloud/vue`, variáveis de tema, sem cor fixa), testando em modo claro e escuro. `npm run lint` roda a checagem de estilo (`dev/tools/check-ui-style.mjs`).
- **Aprender com erros:** toda falha de CI/Integration vira lição em `LESSONS.md` e, se possível, uma checagem rápida. Antes de disparar a Integration (~40 min), rode localmente só os testes afetados e revise as expectativas dos testes novos.
- **PR sempre; merge só quando o mantenedor pedir** (exceção: PRs só de documentação de pendências, com CI verde).
- **Comandos para o mantenedor:** sempre inteiros, com caminhos completos e sem variáveis; nunca só o trecho alterado.
- Após copiar arquivos do app num servidor com PHP-FPM, reinicie o FPM antes de ativar o app.
