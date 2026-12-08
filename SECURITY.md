# Política de segurança · Security policy

> 🇧🇷 Português · 🇬🇧 [English below](#english)

## Como relatar uma vulnerabilidade

**Não abra uma issue pública com detalhes técnicos de uma falha.** Use o relato privado do GitHub:
aba **Security** do repositório → **Report a vulnerability**. Se essa opção não estiver disponível, abra uma issue
com o título "Contato de segurança" **sem nenhum detalhe técnico**; um mantenedor responde pedindo um canal privado.

Inclua, se puder: a versão do app (`occ app:list`), a versão do Nextcloud e do PHP, os passos para reproduzir e o
impacto que você enxerga. Não envie dados reais de obras, senhas nem tokens.

## O que esperar

- Confirmação do recebimento em até **7 dias**.
- Avaliação e, se confirmada, correção em versão de manutenção; falhas altas ou críticas têm prioridade sobre qualquer outra tarefa.
- Crédito no `CHANGELOG.md` se você quiser, depois da correção publicada.

## Versões que recebem correções

Só a **última versão publicada** do app (e a linha de Nextcloud que ela suporta, hoje a 35). O modelo de ameaças e o
que já foi verificado estão em [`docs/security.md`](docs/security.md).

---

## English

### Reporting a vulnerability

**Do not open a public issue with technical details of a flaw.** Use GitHub's private reporting:
the repository's **Security** tab → **Report a vulnerability**. If that option is not available, open an issue titled
"Security contact" with **no technical details**; a maintainer will reply asking for a private channel.

If you can, include: the app version (`occ app:list`), the Nextcloud and PHP versions, steps to reproduce and the
impact you see. Do not send real project data, passwords or tokens.

### What to expect

- Acknowledgement within **7 days**.
- Assessment and, if confirmed, a fix in a maintenance release; high or critical flaws take priority over any other work.
- Credit in `CHANGELOG.md` if you wish, after the fix is released.

### Supported versions

Only the **latest published version** of the app (and the Nextcloud line it supports, currently 35). The threat model
and what has already been verified are in [`docs/security.md`](docs/security.md) (Portuguese).
