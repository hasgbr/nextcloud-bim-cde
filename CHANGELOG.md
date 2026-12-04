# Changelog

Todas as mudanças relevantes deste projeto são documentadas aqui.
Formato: [Keep a Changelog](https://keepachangelog.com/pt-BR/1.1.0/) · Versionamento: [SemVer](https://semver.org/lang/pt-BR/).

## [Unreleased]

### Added
- Estrutura inicial do repositório: plano (`docs/PLANO.md`), regras para agentes (`AGENTS.md`), controle de progresso e lições aprendidas.
- Hooks de privacidade (termos proibidos + gitleaks) e workflow de CI de privacidade.
- Scripts da instância Nextcloud 35.0.3 de desenvolvimento (`dev/setup-nextcloud.sh`, `start.sh`, `occ`, `reset.sh`, `logs.sh`) e receptor SMTP de teste (`dev/tools/smtp-sink.py`, `mail.py`).

### Changed
- Requisito de PHP do app ajustado para 8.3–8.5 (exigência do Nextcloud 35).
