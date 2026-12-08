# Configuration

## Who can create projects

By default only Nextcloud administrators create projects from the web interface. To allow other
people, put them in a Nextcloud group and store the group id in the `project_creators` setting
(a JSON list of group ids):

```bash
occ config:app:set bimcde project_creators --type=array --value='["cde-managers"]'
```

To check the stored value:

```bash
occ config:app:get bimcde project_creators
```

With `--type=array`, the `--value` must be JSON (brackets and quotes), not a comma-separated list.
Check the group id before saving: it is the name shown on the Nextcloud groups screen.

To go back to the default:

```bash
occ config:app:delete bimcde project_creators
```

Whoever creates a project joins it as **CDE administrator** and can then add participants and
teams. The restriction does not apply on the command line (`occ bimcde:project:create`): anyone
with access to `occ` already administers the server.

> The change may take a few seconds to apply to every web server process (local cache of the
> configuration).

In the interface, the same setting is in **Administration › CDE BIM**, under "Who can create projects".
From the terminal: `occ bimcde:setup --creators=cde-managers`.

## Automatic creation of the service account

When the app is enabled and the service account (`service_account`, default `cde`) **does not exist**, BIM CDE creates and protects it (see [installation](installation.md), section 4). An account that already exists is never changed on its own. To turn off automatic creation (for example, when another process creates the account):

```bash
occ config:app:set bimcde auto_provision --value=0
```

To go back to the default: `occ config:app:delete bimcde auto_provision`.

## Viewer fragment cache

The viewer converts each IFC in the browser the first time it is opened and stores the result (the
"fragments") on the server, in the app's data folder, so later openings skip the conversion. People
who can modify the file (the owning team) or are the project's CDE Administrator or Lead appointed
party feed the shared cache; every other user stores only their own. An entry is invalidated by
itself when the file changes, and a weekly job deletes whatever is left without a source file.

The maximum size of each entry (in MB, default 512) is configurable:

```bash
occ config:app:set bimcde fragments_max_mb --type=integer --value=1024
```

The space each user may use for their own cache (users who do not feed the shared one) has its own
quota, in MB (default 2048): `occ config:app:set bimcde fragments_user_max_mb --type=integer --value=1024`.
The shared cache has its own global ceiling, in MB (default 4096):
`occ config:app:set bimcde fragments_shared_max_mb --type=integer --value=8192`. Beyond it, writes to
the shared cache are refused (413) until the weekly job frees space. Only files inside a project
feed the shared cache; a file in someone's personal folder is always cached for that user alone.
Every write to the shared cache appears in the project audit as `fragments.shared_stored`. Cache
space does not count against anyone's quota; limit the request body size in the web server
(`LimitRequestBody` on Apache, `client_max_body_size` on nginx) to about `fragments_max_mb`.

A fragment file is usually 15% to 40% of the IFC size. To empty the cache at once, delete the `fragments` folder inside `appdata_*/bimcde` (in the data
folder) and run `occ files:scan-app-data bimcde`; the viewer converts and stores them again.

## Due-date reminders

A background job that runs every 6 hours (`DueDatesJob`) warns the person an issue is assigned to when its due date is 1 to 3 days away,
is today, or has passed up to 7 days ago (one warning of each kind per due date; changing the due date or reassigning the issue re-arms it). Closed and resolved
issues, issues without an assignee and closed projects are skipped. It needs the system cron (see *Installation*). To
run it by hand: `occ background-job:list | grep DueDatesJob`, then `occ background-job:execute <id> --force-execute`;
running it again the same day sends nothing new. The warnings reach the Nextcloud bell and the Activity stream, and
the e-mail digest unless the user turned it off in *Personal settings › Notifications*.

## Review workflow (sending for review and approval)

Files sent for review are frozen in the project's `_STAGING` folder and, once approved, copied to the shared area. Files larger than
`review_async_bytes` (default 52 428 800 bytes = 50 MiB) are processed by a background job, so the **system cron is required**
(every 5 minutes). Change the limit with `occ config:app:set bimcde review_async_bytes --value=<bytes>`.

If a worker dies in the middle of a copy, `ReviewRecoveryJob` (every 10 minutes) picks the request up again when it has not
advanced for `review_stuck_minutes` minutes (default 30, minimum 5): `occ config:app:set bimcde review_stuck_minutes --value=45`.
Set it above the longest copy you expect. A request stuck in "Sharing…" or "Freezing the file…" for a long time with an error
in the project's audit trail (`review.failed`) needs the administrator's attention.

Delivery packages (authorization by the lead supplier, acceptance by the appointing party) use the same settings: accepting a package of
more than 5 containers, or whose files add up to more than `review_async_bytes`, is published by a background job (`PackageJob`) and a
package stuck in "Being published" is resumed by `ReviewRecoveryJob` after `review_stuck_minutes`. A package that stays in that state with an
error needs the administrator's attention (audit trail: `package.integrity_mismatch` means a shared file was changed outside the application).
See `docs/packages.md`.

Project administrators can allow the author to approve their own submission (off by default; every use is audited) in the project's
**Reviews** tab. See `docs/workflow.md` for the design and the failure behaviour.

## Archive, retention and closing a project

Only a project administrator archives containers and closes a project (**Archive** tab). The retention period (0–100 years, 0 = none) is set there too; it is **informative**: the application warns about archived containers that are expired or expire within 90 days and **never deletes** anything. Closing a project switches every share to read-only for everyone (including administrators), copies the work in progress to `03_ARQUIVADO/_WIP/<TEAM>/` (up to 20 000 files per team; this duplicates their disk space) and writes `<CODE>-final-report.pdf` in the management folder. If a step fails the project stays closed and the page asks to finish closing; `occ bimcde:repair` keeps the shares read-only. Reopening a closed project is not available in the application. See `docs/archive.md`.

## Review checklist

In a project's **Reviews** tab the project administrator chooses the **IFC schemas** the project accepts (`IFC2X3`, `IFC4`, `IFC4X3`; none ticked means any) and the review criteria (the six default ones, one per ISO 19650-4 category, can be turned off or made required; up to 20 own criteria can be added). The schema check reads the header of the frozen IFC file and blocks approval only when the project restricts the schemas; the rule in force at the moment of approval applies, even if it changed after the file was sent. Changes are audited (`review.checklist_changed`). The result of every approval (automatic checks and the criteria the team leader confirmed) is kept in the immutable history of the container. See `docs/workflow.md`.

## Delivery plan (TIDP/MIDP)

The **Deliveries** tab (ISO projects) holds the project's delivery plan: up to 5000 items, each with the planned container ID (checked against the naming convention), team, milestone, due date, person responsible and target state (shared or published). The administrator and the lead supplier edit any team; a team leader edits their own; the appointing party and team members read. The status (delivered, overdue, pending) is computed from the workflow: nobody marks an item as delivered. Export and import use CSV and XLSX with the app's own reader and writer (no spreadsheet library; see ADR-006): import is limited to 4 MB, 5000 rows and 40 columns, rejects XML with a `DOCTYPE`, is rate-limited to 30 per hour per user, simulates before applying and is all-or-nothing. Actions are audited (`deliverable.*`). The D-3 deadline alert and the Dashboard widget do not use the plan yet. See `docs/deliverables.md`. Migration `Version000505Date20261219000000` creates the `bimcde_deliverables` table.

## Metadata exchange (CSV/XLSX)

The **Metadata** tab (ISO projects) exports the document register (ID, title, description, team, state, revision, suitability, classification, dates, size, SHA-256 and path) to CSV or XLSX for every member of the workflow, filtered as the container list is (readers only see what is published). State names and revision codes use the language of the **project documents** (`document_language` in the project settings, or the template language), not the language of the user. Only the administrator imports, and only while the project is active: the import updates title, description, suitability code and classification of existing containers (matched by ID; absent columns are untouched, an empty cell clears the field), simulates before applying, and is all-or-nothing. It never creates containers and never changes state, revision or files. Limits: 4 MB, 5000 rows, 40 columns, 30 imports and 60 exports per hour per user. Actions are audited (`metadata.exported`, `metadata.imported`). No new table or migration. See `docs/metadata-exchange.md`.

## Audit trail integrity and read auditing
Every audit record is sealed with an HMAC-SHA256 chained per project (key derived from the Nextcloud `secret`, so **keep `config.php` safe and do not rotate the secret without resealing**). Check it with `occ bimcde:audit:verify` (for example in a weekly cron job; exit code `1` on a problem) and keep a signed export off the server (`occ bimcde:audit:export`), which is the only way to prove that records were deleted from the end of a trail. Records written before the upgrade to this version were sealed at upgrade time. For sensitive projects, `occ bimcde:project:sensitive <CODE> --audit-reads` records file reads (cost: one lookup per file read on the server while at least one project is audited). See `docs/audit-chain.md` and the runbook entry "The audit verification fails".

## File integrity check
A daily background job (`IntegrityJob`, system cron required) compares the current shared and published copy of every container with the SHA-256 and size recorded when it was approved or accepted, and looks for orphan files in the controlled areas. It reads the content of what changed since the last run plus a 10% daily sample; existence and size are checked for all. Files changed less than 30 minutes ago are left for the next run so an approval in progress is not reported. When it finds something new, the project administrators get a bell notification, the audit trail records `integrity.failed` and the container's CDE tab shows a warning; the Audit tab shows the details. Run it by hand with `occ bimcde:integrity:verify [<CODE>] [--full]` (exit code `1` on problems) and check the rest (folders, groups, shares, members, files, read-only) with `occ bimcde:consistency:check`. Nothing is repaired automatically. See [`../../integrity.md`](../../integrity.md) and the runbook entry "File integrity check fails".
