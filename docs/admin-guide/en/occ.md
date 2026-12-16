# `occ` commands

Run all commands as the web server user, e.g. `sudo -u www-data php occ bimcde:project:list`.
Help texts follow the server default language (`default_language`). The exit code is `0` on success and `1` on error.
Actions recorded in the project audit trail have the actor `occ`.

## Projects and teams

| Command | What it does |
|---|---|
| `bimcde:project:create <CODE> <name> [--template=iso-ptbr\|iso-en] [--description=…]` | Creates the project: folders in the service account, groups `bimcde-<id>-*` and native shares. If anything fails, everything is undone. |
| `bimcde:project:list [--json]` | Lists the projects, with their teams and the number of active participations. |
| `bimcde:team:add <project> <TEAM> <name> [--organization=…]` | Creates a task team: WIP folder, one subfolder per area, group and WIP share. |

## Participations

| Command | What it does |
|---|---|
| `bimcde:member:add <project> <user\|group:<group>> <role> [--team=TEAM]` | Adds a participation. Roles: `admin`, `appointing`, `lead`, `team_lead`, `team_member`, `reader`. The two team roles require `--team`. |
| `bimcde:member:list <project> [--all]` | Lists the participations. `--all` includes ended ones, with date and reason. |
| `bimcde:member:remove <project> <user\|group:<group>> --reason=… [--role=…] [--team=…]` | Ends the participation. The record is kept, and the access that only this participation granted is removed. If there is more than one participation, choose one with `--role` and `--team`. `--reason` is **required**, and the last `admin` participation of the project cannot be ended (add another administrator first). |

The service account and the `bimcde-*` groups cannot be participants.

## Permission diagnostics

`bimcde:access:check <user> <project> [<path>] [--json]` explains what the user can do on a path inside the project folder (e.g. `Obra/01_COMPARTILHADO/ELE` or `WIP/ARQ`). The output shows:
- the user's roles in the project, including those received through a group;
- the project's managed groups the user is in;
- the native shares (layer 1) covering the path, and whether the user is in each share's group;
- the **effective permission**, taken from Nextcloud itself, and the path where the user sees the item;
- the result of the fine rules (layer 2). They only apply to legacy projects with the mask enabled (see "Permission mask"); the output says whether the mask is active.

The letters follow WebDAV: `G` read, `C`/`K` create, `W`/`N`/`V` change or rename, `D` delete, `R` share.

## Repair

`bimcde:repair [<project>] [--dry-run] [--fix-mounts]` compares each active ISO project (or only the given one) with the app database and fixes:
1. missing structural folders, recreated empty. If the whole project folder is gone, nothing is recreated: restore it from the trash bin or from a backup;
2. missing managed groups;
3. missing shares, or shares with changed permissions. A share pointing to another folder only produces a warning;
4. group members. The recorded participations are the source of truth, so anyone added or removed outside the app goes back to the expected state;
5. mounts a member moved or renamed: warning only. With `--fix-mounts`, they go back to `/CDE/<CODE> – <area>`.

The repair never deletes files. Run `--dry-run` first: it shows what would be done without changing anything. Applied fixes are recorded in the project audit trail (`project.repaired`).

## Legacy projects (old structure)

For project folders that already exist and are shared with everyone, there are two independent steps (ADR-004):

1. **Register**: `bimcde:project:import-legacy <owner> <path> <CODE> [--name=…] [--map FOLDER=TEAM,…] [--dry-run]`.
   - Nothing is moved, renamed or shared. Access stays as granted by the existing share.
   - Each mapped folder becomes a team, with write access only for that team. Without `--map`, the subfolders named like team codes (e.g. `ARQ`, `ELE`) are used. These rules take effect once the mask is enabled (below).
   - After registering, add people with `bimcde:member:add`. Teams of legacy projects come only from the map: `team:add` is refused.
2. **Migrate** to the ISO structure: `bimcde:project:migrate-legacy <legacy> <ISO project> [--execute] [--report=file.csv]`.
   - First create the ISO project (`project:create`) and any missing teams (`team:add`). The project must have all the teams in the map.
   - Each file in the team folders is **copied** to `Obra/01_COMPARTILHADO/<TEAM>/…`, and the sha256 is checked at the source and at the destination. The source is never changed.
   - Without `--execute`, the command only lists what it would do. Running it again duplicates nothing: an equal destination is reported as `identical`, and a different destination becomes a `conflict`, which is never overwritten (exit 1).
   - Files outside the team folders (`unmapped`) are not copied. Copy them by hand to Reference or Management if needed.
   - The CSV report contains status, team, source, target, size, sha256, state (`shared`) and revision (`1`, shown as S01 in en and C01 in pt_BR).
   - Only the current content is copied, without the older Nextcloud versions.

To check the copy on disk without relying on the app: `dev/tools/compare-trees.py <source> <target> …` (in the data directory, as the web server user).

## Permission mask (legacy projects)

In a legacy project, the existing share gives everyone edit access. The mask restricts, inside it, what each person can do, according to the project rules. Algorithm and examples in [`docs/permissions.md`](../../permissions.md) (Portuguese).

| Command | What it does |
|---|---|
| `bimcde:project:mask <CODE>` | Shows whether the mask is enabled, how many active participations there are and the shares it does not reach. |
| `bimcde:project:mask <CODE> --enable` | Enables the mask. It applies from the next request on, on every server. |
| `bimcde:project:mask <CODE> --disable` | Disables it: the permissions of the shares apply again. |
| `bimcde:acl:list <CODE> [--json]` | Lists the rules (subject, path, permissions). |
| `bimcde:acl:set <CODE> <subject> <path> <permissions>` | Creates or replaces a rule. Subject: `team:<TEAM>`, `role:<role>` or `role:<role>@team:<TEAM>`. Path relative to the project folder (`/` = the project folder). Permissions: letters `r` (read), `w` (change), `c` (create), `d` (delete), or the words `read` and `work` (= `rwcd`). Read is always kept. |
| `bimcde:acl:set <CODE> <subject> <path> --remove` | Removes the rule. |

Before enabling:
1. add **all** participations (`member:add`). Whoever receives the share without taking part in the project can only read;
2. check with `bimcde:access:check <user> <CODE> <path>`: the layer 2 line shows what the rule will give;
3. when enabling, the command lists public links, e-mail shares, federated shares and re-shares of the folder. The mask does **not** reach them: they keep the permissions they had. Review them and delete those that should not remain.

With the mask enabled:
- without a rule, a path is read-only; the longest prefix rule applies; several participations add up;
- the team folders and the project root cannot be renamed or deleted;
- nobody (except the owner) re-shares or creates links inside the project;
- a closed project is read-only for everyone;
- if the share is of a folder **above** the project, the folders between it and the project are locked too (no rename, delete or share);
- renaming or moving the project folder does not disable the mask.

> **Warning (R-11):** the mask depends on the app. With the app disabled (including when a Nextcloud upgrade disables it), the shares give full edit access again. Upgrade the app **before** Nextcloud and prefer migrating the project to the ISO structure.

## Initial setup

| Command | What it does |
|---|---|
| `bimcde:setup [--creators=<group>[,<group>]] [--retention] [--adopt-account \| --alternative-account \| --use-existing-account]` | Shows the initial setup status and creates and protects the service account **if it does not exist**. `--creators` sets the groups that create projects (replaces the list), `--retention` replaces an unsafe trash bin and versions retention with `90, 365` and `--adopt-account` protects a service account that already exists (removes its password and blocks its login). If the account belongs to a person, `--alternative-account` creates, protects and starts using another one (`cde-bim`, `cde-bim-2`…) without touching the existing one; `--use-existing-account` undoes that and adopts the original. Both only work while no project stores files in the account in use. Can be repeated. The same screen exists in Administration › CDE BIM. |

## Protected service account

The procedure and what it covers are described in [`conta-dona.md`](conta-dona.md).

| Command | What it does |
|---|---|
| `bimcde:service-account:harden [--account=<user>]` | Protects the service account (default `cde`): random password discarded, e-mail removed, tokens revoked and login blocked. The account stays enabled. Can be repeated. |

## Sensitive project

In a sensitive project, there are no public links, and no e-mail, federated, Teams, Talk or Deck shares inside the project folder. See [`conta-dona.md`](conta-dona.md).

| Command | What it does |
|---|---|
| `bimcde:project:sensitive <CODE>` | Shows whether the sensitive mode is enabled. |
| `bimcde:project:sensitive <CODE> --enable` | Enables the mode. Lists the external shares that already exist, without removing them. |
| `bimcde:project:sensitive <CODE> --disable` | Disables the mode. |
| `bimcde:project:sensitive <CODE> --audit-reads` / `--no-audit-reads` | Records (or stops recording) file reads of the project in the audit trail. Only for sensitive projects; costs one lookup per file read on the server. |
| `bimcde:audit:verify [<CODE>] [--file=<path>] [--json]` | Checks the hash chain of the audit trail (all chains, or one project). With `--file`, checks a signed export and compares it with the database. Exit code `1` if anything fails. |
| `bimcde:audit:export <CODE> --output=<path>` | Writes the signed audit trail of a project (JSON, mode 0600, never overwrites). Keep a copy off the server. Recorded as `audit.exported`. |
| `bimcde:integrity:verify [<CODE>] [--full] [--grace=<s>] [--json]` | Checks the current copies of every container (existence, size and SHA-256 against the recorded decisions) and looks for orphan files in the controlled areas. Stores the result, audits it and notifies the project administrators, like the daily job. `--full` reads every file (the daily job reads what changed plus a 10% sample); files changed less than `--grace` seconds ago (default 1800) are left for the next run. Exit code `1` on any problem. See [`../../integrity.md`](../../integrity.md). |
| `bimcde:reconcile [<CODE>] [--since=YYYY-MM-DD[THH:MM]] [--ack] [--json]` | Runs now the reconciliation that the app schedules by itself when it is re-enabled or updated ([ADR-010](../../adr/ADR-010-reconciliacao.md)): **fixes** ISO projects like `repair`, runs the integrity check and, for legacy projects, lists the files changed while the app was off (flagging those outside the team folders). `--ack` marks the last result as reviewed and removes the warning from Administration › Overview. Exit code `1` if there is something to review. |
| `bimcde:consistency:check [<CODE>] [--json]` | Read-only: `bimcde:repair --dry-run` plus existence, size and orphans of the files, without reading contents and without storing or notifying anything. Exit code `1` on any finding. |

## Deletion lock and backup

The procedure and what the lock covers are in [`conta-dona.md`](conta-dona.md), section 7.

| Command | What it does |
|---|---|
| `bimcde:protection:unlock <account> --reason "<reason>"` | Step 1 of 2: prepares the deletion of a protected account and prints a 12-character code. Only the hash of the code is stored. `--reason` is mandatory and goes to the audit trail (`account.unlock_requested`). |
| `bimcde:protection:confirm <code>` | Step 2 of 2: confirms the code. The unlock is valid for 10 minutes and for **one** deletion of the account; any deletion attempt uses it up. An unlock for another account, an expired one or an already used one has no effect. |
| `bimcde:backup:mark-verified` | Records today's date as the date of the last backup restore test. The setup check "CDE BIM: backup restoration test" warns if none was recorded or if more than 180 days have passed. |

These commands only work from the server terminal; there is no equivalent in the interface.
