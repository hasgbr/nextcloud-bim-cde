# Nextcloud BIM CDE

> 🇧🇷 Português · 🇬🇧 [English below](#english)

App para Nextcloud que implementa um **Ambiente Comum de Dados (CDE)** para projetos BIM, alinhado à série ABNT NBR ISO 19650 e à ABNT PR 1015:

- obras com equipes de tarefa e permissões por disciplina (sem o app Group Folders);
- fluxo de estados de contêineres de informação: Em andamento → Compartilhado → Publicado → Arquivado, com o nome e a letra no idioma da interface;
- visualizador IFC (bibliotecas da [That Open Company](https://thatopen.com)) e PDF;
- apontamentos BCF sobre modelos IFC e pranchas PDF, com import/export `.bcfzip`;
- notificações, auditoria e verificação de integridade.

**Status:** beta (v0.5: obras, equipes e permissões, visualizador IFC/PDF, apontamentos BCF, notificações e o fluxo ISO 19650 completo; fase 7 em andamento: desempenho, segurança e atualização verificados, publicação na App Store pendente). Faça um teste num ambiente de homologação e mantenha backup antes de usar em produção. Compatibilidade: Nextcloud 35 (testado em 35.0.3 e 35.0.4rc2), PHP 8.3 a 8.5.

**Instalar:** cada release traz o pacote pronto (`bimcde-<versão>.tar.gz` e `.sha256`) em [Releases](https://github.com/hasgbr/nextcloud-bim-cde/releases). Passo a passo: [`docs/admin-guide/pt_BR/instalacao.md`](docs/admin-guide/pt_BR/instalacao.md).

- Guia do usuário: [`docs/user-guide/pt_BR/`](docs/user-guide/pt_BR/README.md) · guia do administrador: [`docs/admin-guide/pt_BR/`](docs/admin-guide/pt_BR/README.md)
- Arquitetura: [`docs/architecture.md`](docs/architecture.md) · API interna (não pública): [`docs/api.md`](docs/api.md)
- Segurança: [`docs/security.md`](docs/security.md) · compatibilidade e atualização: [`docs/compatibility.md`](docs/compatibility.md) · operação: [`docs/runbook.md`](docs/runbook.md)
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

**Status:** beta (v0.5: projects, teams and permissions, IFC/PDF viewer, BCF issues, notifications and the full ISO 19650 workflow; phase 7 in progress: performance, security and upgrade verified, App Store publication pending). Try it on a staging system and keep backups before any production use. Nextcloud 35 (tested on 35.0.3 and 35.0.4rc2), PHP 8.3 to 8.5.

**Install:** every release ships the ready-made package (`bimcde-<version>.tar.gz` and `.sha256`) under [Releases](https://github.com/hasgbr/nextcloud-bim-cde/releases). Step by step: [`docs/admin-guide/en/installation.md`](docs/admin-guide/en/installation.md).

Guides: [user guide](docs/user-guide/en/README.md) · [administrator guide](docs/admin-guide/en/README.md). The technical documents (architecture, internal API, security, compatibility, runbook) and the detailed plan are in Portuguese under [`docs/`](docs/PLANO.md). Licence: AGPL-3.0-or-later.
