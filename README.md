# Nextcloud BIM CDE

> 🇧🇷 Português · 🇬🇧 [English below](#english)

App para Nextcloud que implementa um **Ambiente Comum de Dados (CDE)** para projetos BIM, alinhado à série ABNT NBR ISO 19650 e à ABNT PR 1015:

- obras com equipes de tarefa e permissões por disciplina (sem o app Group Folders);
- fluxo de estados de contêineres de informação: Em andamento → Compartilhado → Publicado → Arquivado, com o nome e a letra no idioma da interface;
- visualizador IFC (bibliotecas da [That Open Company](https://thatopen.com)) e PDF;
- apontamentos BCF sobre modelos IFC e pranchas PDF, com import/export `.bcfzip`;
- notificações, auditoria e verificação de integridade.

**Status:** alfa (fase 1 concluída: obras, equipes, permissões, legado e trava da conta dona). Ainda não use em produção. Compatibilidade: Nextcloud 35.

**Instalar:** cada release traz o pacote pronto (`bimcde-<versão>.tar.gz` e `.sha256`) em [Releases](https://github.com/hasgbr/nextcloud-bim-cde/releases). Passo a passo: [`docs/admin-guide/pt_BR/instalacao.md`](docs/admin-guide/pt_BR/instalacao.md).

- Plano completo: [`docs/PLANO.md`](docs/PLANO.md)
- Andamento: [`PROGRESS.md`](PROGRESS.md)
- Ambiente de desenvolvimento: [`docs/dev-setup.md`](docs/dev-setup.md)
- Lista de QA manual para o app instalado: [`docs/qa-manual.md`](docs/qa-manual.md)
- Regras para contribuidores e agentes: [`AGENTS.md`](AGENTS.md)

Licença: [AGPL-3.0-or-later](LICENSE).

---

## English

Nextcloud app providing a **Common Data Environment (CDE)** for BIM projects, aligned with ISO 19650 and the Brazilian ABNT PR 1015 recommended practice:

- projects with task teams and per-discipline permissions (no Group Folders);
- information container states: Work in progress → Shared → Published → Archived, with names and letters localized to the user's language;
- IFC viewer (That Open Company libraries) and PDF viewer;
- BCF issues on IFC models and PDF sheets, with `.bcfzip` import/export;
- notifications, audit trail and integrity checks.

**Status:** alpha (phase 1 done: projects, teams, permissions, legacy import and the owner-account lock). Not for production use yet. Nextcloud 35.

**Install:** every release ships the ready-made package (`bimcde-<version>.tar.gz` and `.sha256`) under [Releases](https://github.com/hasgbr/nextcloud-bim-cde/releases). Step by step: [`docs/admin-guide/en/installation.md`](docs/admin-guide/en/installation.md).

The detailed plan (in Portuguese) is in [`docs/PLANO.md`](docs/PLANO.md). Licence: AGPL-3.0-or-later.
