# CLAUDE.md

Este projeto segue as regras de [`AGENTS.md`](AGENTS.md) e o plano em [`docs/PLANO.md`](docs/PLANO.md).
Leia ambos, além de `PROGRESS.md` e `LESSONS.md`, antes de começar qualquer etapa.

Lembretes críticos:
- O repositório é **público**: nunca commitar dados pessoais, nomes reais de obras/clientes, credenciais ou texto de normas (ver AGENTS.md §0.5).
- Rode `dev/install-hooks.sh` uma vez por clone para ativar os hooks de privacidade.
- Siga o roteamento de modelos (AGENTS.md §0.6) e escale quando os gatilhos ocorrerem.
- Interface: siga [`docs/ui-style.md`](docs/ui-style.md) (componentes `@nextcloud/vue`, variáveis de tema, sem cor fixa). `npm run lint` roda a checagem de estilo (`dev/tools/check-ui-style.mjs`).
