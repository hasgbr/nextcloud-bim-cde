# Pesquisas técnicas

Cada arquivo registra APIs reais encontradas (caminho do arquivo, classe, método, versão/commit). Nunca inventar nomes de API.

| Arquivo | Tema | Etapas que dependem |
|---|---|---|
| [nc35-storage-wrappers.md](nc35-storage-wrappers.md) | Registro e ordem de storage wrappers; armadilhas da classe base (máscara, camada 2) | 0.9, 1.6 |
| [nc35-sharing.md](nc35-sharing.md) | `OCP\Share\IManager`, eventos, posição da montagem (`VerifyMountPointEvent`), dono desativado, app `sharing` novo | 1.3, 1.9, 1.10 |
| [nc35-user-deletion.md](nc35-user-deletion.md) | `User::delete()`, ordem dos listeners, `AbortedEventException`, lixeira | 1.9, 1.10, 5.11 |
| [nc35-security-1.9.md](nc35-security-1.9.md) | Bloqueio de login da conta de serviço, tokens, senha aleatória, setup check, obra sensível (`RestrictInteractionEvent`), eventos de nó e grupo | 1.9, 1.10, 5.11 |
| [nc35-frontend.md](nc35-frontend.md) | Versões das libs, `@nextcloud/files` 4.1.1 (ações, aba Web Component, colunas), CSP | 0.5, 1.8, 2.1, 2.5, 5.4 |
| [nc35-notifications-activity.md](nc35-notifications-activity.md) | Notifier, Activity, Dashboard, jobs, setup checks | 1.9, 4.x, 5.3, 5.11 |
| [opencde.md](opencde.md) | Fluxos BCF-API 3.0, Foundation 1.1, Documents 1.0 → modelo interno (sem API externa) | 3.x, 5.x |
| [thatopen.md](thatopen.md) | Stub: o que registrar da That Open após o `npm install` | 0.5, 2.x, 3.4 |
