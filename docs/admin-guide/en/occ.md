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
| `bimcde:member:remove <project> <user\|group:<group>> [--role=…] [--team=…] [--reason=…]` | Ends the participation. The record is kept, and the access that only this participation granted is removed. If there is more than one participation, choose one with `--role` and `--team`. |

The service account and the `bimcde-*` groups cannot be participants.

## Permission diagnostics

`bimcde:access:check <user> <project> [<path>] [--json]` explains what the user can do on a path inside the project folder (e.g. `Obra/01_COMPARTILHADO/ELE` or `WIP/ARQ`). The output shows:
- the user's roles in the project, including those received through a group;
- the project's managed groups the user is in;
- the native shares (layer 1) covering the path, and whether the user is in each share's group;
- the **effective permission**, taken from Nextcloud itself, and the path where the user sees the item;
- the result of the fine rules (layer 2). They are inactive until step 1.6 and only apply to legacy projects.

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
   - Each mapped folder becomes a team, with write access only for that team. Without `--map`, the subfolders named like team codes (e.g. `ARQ`, `ELE`) are used. These rules take effect with the permission mask (step 1.6).
   - After registering, add people with `bimcde:member:add`. Teams of legacy projects come only from the map: `team:add` is refused.
2. **Migrate** to the ISO structure: `bimcde:project:migrate-legacy <legacy> <ISO project> [--execute] [--report=file.csv]`.
   - First create the ISO project (`project:create`) and any missing teams (`team:add`). The project must have all the teams in the map.
   - Each file in the team folders is **copied** to `Obra/01_COMPARTILHADO/<TEAM>/…`, and the sha256 is checked at the source and at the destination. The source is never changed.
   - Without `--execute`, the command only lists what it would do. Running it again duplicates nothing: an equal destination is reported as `identical`, and a different destination becomes a `conflict`, which is never overwritten (exit 1).
   - Files outside the team folders (`unmapped`) are not copied. Copy them by hand to Reference or Management if needed.
   - The CSV report contains status, team, source, target, size, sha256, state (`shared`) and revision (`1`, shown as S01 in en and C01 in pt_BR).
   - Only the current content is copied, without the older Nextcloud versions.

To check the copy on disk without relying on the app: `dev/tools/compare-trees.py <source> <target> …` (in the data directory, as the web server user).
