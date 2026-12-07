# N3 review — step 5.5 (delivery packages, decision B)

Scope: uncommitted working tree (2026-12-07). Files: `lib/Service/PackageService.php`, `lib/Workflow/PackageStateMachine.php`, `lib/Controller/PackageController.php`, `lib/Db/Package*.php`, `lib/Migration/Version000504Date20261218000000.php`, `lib/Pdf/SimplePdf.php`, `lib/BackgroundJob/PackageJob.php`, `lib/BackgroundJob/ReviewRecoveryJob.php`, the diff in `lib/Service/ReviewService.php` and `lib/Service/ContainerHistoryService.php`, `tests/Server/Api/PackageApiTest.php`. Method: read-only, plus `php -l` (all files pass). The server suite was not run.

Summary: authorization per route and per phase is correct and fails closed, the PDF writer cannot be injected, and the file copy and verification follow the decision-A pattern. The serious problems are in liveness and atomicity:
- a package can stay in `accepting` forever and keep its containers locked;
- items are published one at a time, so a stuck package is a partial acceptance;
- the open-slot lock is check-then-act against `ReviewService`, so it can be raced;
- the acceptance lease does not detect when a run loses it, and `commitItem` has no compare-and-set, so a slow run can publish the same item twice.

---

## Critical

None.

## High

### H1. A package can stay in `accepting` forever, and its containers stay locked with it (no exit path)
`PackageService.php:528-555` (`process`), `:682-694` (`fail`), `:563-576` (`recoverStuck`); `PackageMapper.php:102` (`findStuck`).

Any failure that will not go away on its own keeps the package in `accepting` (`fail()` → `noteError`). Nothing moves it out: `reject` refuses `accepting` (test line 353 confirms the 409), and no admin or occ abort exists (`docs/packages.md` lists this as a known limitation). Because `open_slot` is released only in `finish()`, **every container in the package stays locked for good**: `ReviewService::approve` and `withdraw` return 409 for ever, so no new shared revision of those containers can ever be approved. These failures never clear:
- The acceptor loses the `appointing` role (membership edited, user removed) before the async job runs or while a retry is pending (`:542`). No one else can re-accept, because the status is no longer `authorized`.
- `decided_by` is null. `accept()` claims `ACCEPTING` at `:501` and only then sets `decidedBy` in a separate, non-transactional update (`:504-507`). If the process dies between the two, the actor is `''` and the role check fails for ever.
- The container changed under the package (see H2): `publishItem` throws "The container changed after the package was authorized" (`:588-590`) on every retry.
- The previous published copy no longer matches its recorded hash (`:713-716`), a different file sits at the published name (`:604-606`), or the team folder of an area is missing (`:1064-1070`).

Secondary effects:
- The recovery job retries each such package every `review_stuck_minutes`, re-hashing the failing item (which can be large) each time.
- `findStuck` returns at most 20 rows ordered by `id ASC`. Once 20 packages are permanently broken, **newer stuck packages are never recovered** (starvation).
- `recoverStuck` runs up to 20 × 200 item publications in one `TimedJob` run.

Fix:
1. Write `decided_by`/`decision_comment` in the same conditional UPDATE as the claim (extend `claim()` or add `claimAccept(id, uid, comment)`).
2. Add a terminal exit. For example, an admin or `lead` action (and an occ command) "abort acceptance" that moves `accepting → failed`/`rejected`, releases the slots and records what was already published. Alternatively, after N attempts, release the slots of items that were not published.
3. Cap retries (attempt counter or backoff). Order `findStuck` by `touched_at ASC` so broken packages cannot starve others.
4. Decide explicitly what happens when the acceptor loses the role. For example, allow any current `appointing` user to resume, or move the package back to `authorized` when nothing was published yet.

### H2. The open-slot lock and `ReviewService` are check-then-act on two tables: a shared container can change after it is frozen
`PackageService.php:342-364` (checks outside the transaction) vs `:366-398` (freeze). `ReviewService.php:220-226` (`approve`), `:288-300` (`withdraw`), `:449` (`performApprove`), `:518-554` (`commitApproval`).

Race 1 (approve vs submit). Container X has a `pending` review R.
1. Lead C submits a package that contains X. `submit` reads `R.status = pending` (`:350`) and then hashes every item outside any transaction. With many or large files this takes seconds to minutes.
2. Meanwhile the team lead approves R. `approve` sees no open package item (`:220`) and `performApprove` re-checks at `:449` (still none, because the submit has not committed). It copies the file, archives S01, deletes the old shared file and commits S02.
3. `submit` then commits: the item freezes `rev_number = 1` and the fileid of the deleted S01 file, and sets `open_slot = 1`.

Result: a package is submitted and can be authorized for content that is no longer the shared revision. On accept, `publishItem` throws at `:588` on every retry, and you end up in H1 with X locked for ever. Other items of the same package may already be published (H3).

Race 2 (withdraw vs submit). `withdraw` checks `findOpenByContainer` (`:291`) and then `claimState` (`:299`). It interleaves with `submit` in the same way, and X becomes `wip` while it is frozen in a package.

Nothing re-validates inside either transaction: `submit` does not re-read the container, and `commitApproval` does not check the package slot.

Fix: serialize both writers on the container row.
- In `submit`'s transaction, for each item do a conditional `UPDATE bimcde_containers SET updated_at = updated_at WHERE id = ? AND state = 'shared' AND shared_rev = ? AND fileid_shared = ?` and require 1 affected row. This takes the row lock and validates the frozen values. Then insert the slots.
- In `commitApproval` and `withdraw`'s transaction, take the same row lock first (their existing `claimState` or a conditional update on `shared_rev`), then check `findOpenByContainer` **inside** the transaction.

Add a test that interleaves the two (for example, approve between the hashing and the claim through a test hook) to prove it.

### H3. Acceptance is not all-or-nothing: items are published one by one, and a failure leaves a partially published package
`PackageService.php:545-551`. Test `testATamperedSharedFileBlocksTheSubmissionAndTheAcceptance` (lines 341-351) asserts this behaviour on purpose.

`docs/packages.md` and the class docblock say the package is decided whole, "o pacote inteiro é publicado ou nada é". In practice, item 1 becomes P(n) in `02_PUBLICADO`:
- the container goes to `published`;
- an immutable `accepted` revision row is written;
- the previous P(n-1) is archived and removed from `02_PUBLICADO`.

All of this happens before item 2 is even checked. If item 2 fails for good (H1), readers consume item 1 as published while the package was never accepted. Nothing can undo it, because `accepted` rows are insert-only and nothing rolls back. This is partial acceptance in fact, which goes against ISO 19650 decision B semantics.

Fix:
- Add a **pre-flight pass** before the first destructive step. For each item, verify all of the following:
  - container state and `shared_rev`;
  - the source exists and its sha256 matches;
  - the destination and archive team folders exist;
  - the current published file matches `lastPublished` and no foreign file sits at the target name;
  - the acceptor's role.
- Copy every item to its temporary name, then do the swaps, then commit all `accepted` rows and the package state in **one** DB transaction. The swap phase is short metadata operations; on resume it is completed with the same sha256 logic.
- Until the package is `accepted`, do not set the container to `published` or tag it.
- At minimum, correct the documentation and the UI text so they do not promise "nothing is published".

### H4. The lease does not detect loss, and `commitItem` has no compare-and-set: a slow item can be published twice
`PackageService.php:534, 548` (lease renewal), `:632-655` (`commitItem`); `PackageMapper.php:74-85`.

The renewal at `:548` re-reads `touched_at` and CASes on that fresh value, so **it always succeeds**. A run that has lost its lease never finds out.

Scenario:
1. One item takes longer than `review_stuck_minutes` (minimum 5): a multi-GB IFC on slow or object storage is hashed 3–4 times and copied once or twice in `publishItem`. `touched_at` is not refreshed during the item, so `ReviewRecoveryJob` (every 10 min) starts a second `process()`, whose lease succeeds.
2. Run B sees `published_rev IS NULL`. Depending on timing, either:
   - B deletes A's half-written `.ID.ext.pkgN` temp file (`:609`), and A fails; or
   - A finishes the move first. B then sees `$already` (`:596`) and calls `commitItem` again.
3. `commitItem` does not condition on the item still being unpublished. It inserts a **second `accepted` row (P(n+1))** for the same file, increments `published_rev` twice, and overwrites the item.

Result: duplicated immutable history and a skipped revision number.

Fix:
- Have `lease()` return the token it wrote (`now()` value) and renew with that token. If renewal fails, abort the run without writing.
- Inside `commitItem`'s transaction, add a conditional `UPDATE bimcde_pkg_items SET published_rev = ?, published_fileid = ? WHERE id = ? AND published_rev IS NULL` and require 1 row before inserting the revision. Also add a conditional update on the container (`published_rev = :expected`).
- Refresh `touched_at` during long copies (for example, every N chunks), or make the stuck threshold for packages larger than the worst-case item time.

### H5. A submit racing an edit can submit a package whose items are not frozen
`PackageService.php:333` (items read outside the transaction), `:371-387` (`items->update`), against `update()` at `:276-296`.

Scenario:
1. Lead A submits package P. `submit` reads items {1, 2} and starts hashing.
2. The creator (team_lead B) or another lead saves an edit to the draft. `update()` claims draft→draft, deletes items 1 and 2, inserts items 3 and 4, and commits.
3. `submit`'s claim draft→submitted then succeeds, because the status is still `draft`. `items->update($i)` on the deleted rows 1 and 2 affects 0 rows; `QBMapper::update` does not check affected rows.

P becomes `submitted` with items 3 and 4 that have `rev_number`, `sha256`, `fileid` and `open_slot` all NULL:
- the containers are not locked (no slot);
- `authorize` writes history rows with rev 0 and a NULL sha;
- `accept` fails at `:588` (H1).

The checksum guarantee of decision B is bypassed. This also happens if one user submits in one tab and saves in another.

Fix: after the claim inside `submit`'s transaction, re-read `findByPackage` and require the same set of item ids as the frozen set (otherwise 409). Alternatively, check the affected row count of each item update (a custom conditional UPDATE `... WHERE id = ? AND package_id = ? AND open_slot IS NULL`) and abort if it is not 1.

## Medium

### M1. A non-accepted revision becomes readable in `02_PUBLICADO` before the decision completes
`PackageService.php:607-616`.

The temporary copy `.<ID>.<ext>.pkg<N>` is written into the published team folder. Anyone with read access to `02_PUBLICADO` can read it, and that includes `reader` users, who should only see published content. It may also show up in Activity. It stays there if the run fails after copying (for example, `existing->delete()` or `move` throws), and in the H1/H3 states it can stay indefinitely.

Fix: copy into `_STAGING/pkg-<N>/` (same storage, not visible to readers), verify there, then `move()` into place, so the swap is a rename. On terminal failure, delete the leftover temp copies.

### M2. The archive copy of the previous publication is not checked against the hash that was verified
`PackageService.php:711-726`.

`$actual` comes from one read (`:712`). The archive copy is a second read (`:725`). `FileCopier::copy` checks that the destination matches the stream it read, but nobody compares `copy['sha256']` with `$actual` or `$last->getSha256()`. If the published file changes between the two reads (storage-level write, external storage), the archive holds content that does not match the recorded P(n-1) hash, and the original is then deleted (`:617-619`). The same pattern exists in `ReviewService::archivePrevious` (`:585`).

Fix: `$copy = $this->copier->copy(...)`. If `$copy['sha256'] !== $actual`, delete the copy and throw.

### M3. The `(container_id, open_slot)` unique index does not work on Oracle
`Version000504Date20261218000000.php:83`. The same pattern exists in `Version000502...:63`.

Oracle treats composite keys where only some columns are NULL as duplicates. `(42, NULL)` twice violates the index. Draft items are inserted with `open_slot = NULL` (`addItem`, `:944-951`). On Oracle, a second draft (or any later package) with the same container then fails with a unique violation, and so does releasing the slot of a second closed package. The project explicitly follows Oracle rules (`docs/architecture.md:55`). On MySQL, PostgreSQL and SQLite the behaviour is correct.

Fix (new migration): use a single nullable column, for example `open_container_id` (= `container_id` while the package is open, NULL afterwards), with a single-column unique index. Every supported database, Oracle included, allows several NULLs in a single-column unique index. Do the same for reviews.

### M4. The list endpoint makes N+1 queries
`PackageService.php:124-132`, `:149-193`, `:835-857`.

`list()` → `canSee()` calls `getRoles` and (for team users) `findByPackage` for each package. `present()` then calls `roles()`, `findByPackage` again, and `containers->find` plus `teams->find` for each item, plus `users->get`. With 200 packages × 200 items (both caps), `GET /packages` makes tens of thousands of queries on every call, and the UI polls while a package is `accepting`. `candidates()` also calls `findOpenByContainer` once per shared container. `PackageItemMapper::findByPackages` exists but is unused. `findByProject` silently truncates at 200 packages.

Fix: load roles and teams once per request. Load items with `findByPackages`, and containers and teams in one `IN (...)` query each. Paginate, or at least drop the silent truncation.

## Low

### L1. The transmittal table runs past the right margin, so the printed SHA-256 can be clipped
`PackageService.php:791, 806`; `SimplePdf.php:44-46, 82-96`.

At 8 pt, `columns()` = 104 characters. The items row is 34+5+5+64+2·3 = **114** characters, which is 547 pt starting at x = 48 and ends at 595.2 pt on a 595.28 pt page. The last hash characters sit on the paper edge and are lost on printers with non-printable margins, and the hash is the point of the report. The decisions row is 112 characters (it also runs past the margin).

Fix: shrink widths to fit 104 (for example, `[26, 4, 4, 64]`), or use 7 pt for the table. Add an assertion in `row()` that `sum(widths) + 2·(n-1) <= columns(size)`.

### L2. Column padding counts bytes, not characters
`SimplePdf.php:92`. `str_pad` pads by bytes, but `wrap()` counts code points. Any non-ASCII text in a cell (for example, a display name "João" or a comment) shortens the padding, and the following columns shift left. Use `mb_str_pad` (PHP 8.3+), or pad after `encode()`.

### L3. Non-Latin and decomposed text
`SimplePdf.php:206-209`.
- NFD input (common for names typed on macOS) such as "e" followed by U+0301 becomes "e?", because U+0301 is not in cp1252. Normalize to NFC first (`Normalizer::normalize`).
- Cyrillic, Greek and CJK titles become all `?`. This is documented in `packages.md`, but the transmittal is a record of the decision: at least add a warning line when replacement happened.
- `/Title` in the Info dictionary is written in WinAnsi bytes; PDF text strings should be PDFDocEncoding or UTF-16BE. Use UTF-16BE with a BOM for the Info title.

### L4. The footer is not wrapped
`SimplePdf.php:165-169`. Footer = project code plus a title of up to 255 characters, at 7 pt, where about 118 characters fit. Long titles run off the page and hide the page counter. Truncate the title in the footer.

### L5. The stored `error` text and the transmittal mix languages
- `PackageService.php:684-686` stores `ProjectException` messages translated into the language of whoever triggered the run (the job uses the default language), or untranslated English `RuntimeException` text. `present()` (`:189`) then shows it to every viewer. `FileCopier` messages contain file names; these are container names, so no new leak.
- `displayName()` (`:1100`) uses the request `$this->l` for "Removed user" inside a transmittal that is otherwise in the document language.

Fix: store an error code and translate it at presentation time. Pass `$l` to `displayName` in the transmittal.

### L6. `delete()` skips `assertWorkflow`
`PackageService.php:300-316`. Drafts can be deleted in closed and legacy projects, while create, update and submit are refused there. Add `assertWorkflow($project)`.

### L7. Identical content skips the archive
`PackageService.php:596, 624-626`. If the new shared revision is byte-identical to the current publication, `$already` is true. No archive copy of P(n-1) is made, and P(n) is recorded with the **same fileid** as P(n-1). The history link for P(n-1) then resolves to nothing (`archivedPublishedFile` finds no folder). This branch is meant for resuming after a crash, not for identical content. Fix: use `$already` only when `$existing->getId() !== $container->getFileidPublished()` (that is, the file was placed by this package), or always archive the previous publication.

### L8. A stale published file with another name is never removed
`publishItem` does not delete `$previous` when its name differs from `$name`, unlike `ReviewService::performApprove` at `:494-500`. With legacy-imported published files, or an extension change, the old P(n-1) stays in `02_PUBLICADO` tagged "Published", next to P(n).

### L9. No separation of duties
- A `lead` can create, submit and authorize their own package. The analogous decision-A guard is `allow_self_approval`.
- A user who holds both `lead` and `appointing` can authorize and accept the same package.

ISO 19650 does not strictly forbid either, but at least audit it (`package.self_authorized`) or make it configurable as in decision A.

### L10. `submit()` has smaller gaps
- Shared containers without an `approved` revision row (legacy-migrated) can never be packaged: `lastApproved()` returns null and you get the "could not be found" FAILED at `:355-357`. Consider at least a clearer message.
- An integrity mismatch returns HTTP 500 (FAILED). A 409 or 422 would fit better for a client error; 500 reads as a server bug.
- `ext` comes from the shared file name (`:377`) into a 16-character column. Naming validation probably bounds it, but nothing here checks.

### L11. Tagging after the commit
`PackageService.php:628`. If `tagger->tag` throws after `commitItem`, `fail()` records a failure. On resume the item is skipped, so the published file stays untagged for ever. Wrap tagging in try/log, as the docs promise ("tag failures only go to the log").

### L12. A lost `finish()` claim is logged as a failure
`PackageService.php:661-663`. When a concurrent run already finished the package, this run logs `package.failed` and returns FAILED to the caller, although the package is `accepted`. Treat "already accepted" as success.

## Info

- **I1. Who sees what.** Team members see non-draft packages that contain one of their items, together with every other item (other teams' shared container ID, title, team code, sha256, size). This matches the visibility of `01_COMPARTILHADO`, so no leak found. File ids are never presented. The history uses `openable()` per user, which is correct.
- **I2. The appointing party accepts without content links.** `present()` exposes no links to the shared files (correctly, no fileids). If `appointing` cannot read `01_COMPARTILHADO`, they accept blind; worth a design decision (for example, a read-only review link per item).
- **I3. Suitability is not updated on publication.** The container keeps its shared-state suitability code when it becomes Published. ISO expects an authorized or published suitability (A/B codes), so `commitItem` should set it, or ask the appointing party for it.
- **I4. Visibility for users with two roles.** In `canSee`, an `appointing` user who also has a team role is evaluated only as `appointing` (early return, `:843-846`), so they do not see their team's submitted packages. This is harmless but surprising.
- **I5. `PackageStateMachine` is only partly used.** `isOpen()` and `openStatuses()` are unused, and `reject`/`submit` do not go through `next()`. Either use it everywhere or trim it.
- **I6. Folder names depend on the document language.** The archive folder name (`P01`) depends on `document_language`. If the setting changes, `archivedPublishedFile` no longer finds older archives. The same applies to `ReviewService::archivedFile`.
- **I7. Test gaps** in `PackageApiTest`:
  - Concurrency: submit vs approve, submit vs withdraw, submit vs update, two concurrent `process()` calls or an expired lease.
  - The acceptor losing `appointing` before the job runs.
  - Closed and legacy projects (all mutating routes).
  - A team member (`arq1`) seeing a submitted package, and an unrelated team or reader getting 404 on `show` and `transmittal`.
  - PUT, DELETE and submit by a team_lead on another team_lead's draft (IDOR). The code returns 404, but no test covers it.
  - Crash between `existing->delete()` and `move()`.
  - The 200-item cap, and non-Latin or NFD text in the PDF.
  - `findStuck` starvation.

## Checked and OK

- All routes are `#[NoAdminRequired]` with CSRF (no `NoCSRFRequired`). `memberProject()` gives non-members 403, the same response as for a missing project. Each package is scoped to its project in `find()`, so a cross-project package id gives 404.
- Phase roles: authorize = `lead` only (admin 403, tested); reject at `submitted` = `lead`; accept and reject at `authorized` = `appointing`. The role is checked against the stale stage, but the claim uses `[$stage]`, so a concurrent phase change makes the claim fail. No route accepts or rejects single items.
- `team_lead`: can create only with containers of teams they lead (`pickContainers`), can edit, submit and delete only their own drafts (`canManage` plus `canSee`), and `mayPackage` is re-checked at submit.
- Concurrent authorize/reject/accept: `PackageMapper::claim` is a correct compare-and-set; double accept and double authorize return 409 (tested).
- `process()` re-checks that the project is active and ISO, and that the acceptor is still `appointing`.
- File copy: the source is re-hashed right before the copy, and the copy's own stream hash plus a destination re-read are compared with the frozen sha256. The old published file is deleted only after the new copy is verified. A crash between the move and the commit is recognised by sha256. The archive never overwrites a different file (it throws).
- `ReviewService` guards in `approve`, `withdraw` and `performApprove` are present and fail safe (`performApprove` returns to `pending`, non-destructive). The race in H2 is the remaining gap.
- PDF: the string escaping (`\`, `(`, `)`), the removal of control characters and CR, and the line split on `\R` rule out content-stream injection. Lengths are bounded by the stream; 200 items with 5000-character comments are a few hundred KB, with no memory concern. Output is deterministic, and the controller sends `nosniff`.
- Input validation: title and milestone are whitespace-normalized and length-capped; comments are capped at 5000; container ids are int-only, deduplicated and capped at 200. Error messages are translated and generic, and `AccessDeniedException` details are not returned.
- l10n: every `$l->t()` and `$this->l->t()` call takes a literal string. All transmittal and status strings checked exist in `l10n/pt_BR.json`.
- History links: `archivedPublishedFile` builds the path from DB codes, with no traversal, and the link is gated by `openable()` for each user.
- No dependency cycle: `ReviewService` depends on `PackageItemMapper`, not on `PackageService`.
- `php -l`: no syntax errors in any file in scope.


## Resolution (applied in the same step, before the merge)
| Finding | Resolution |
|---|---|
| H1 stuck `accepting`, no exit | Pre-flight check of every item before any file is touched. If it refuses, the package goes back to `authorized` with the reason in `error` (409), and the appointing party accepts again or rejects. The containers are never locked by a cause that does not go away. A run that fails after it started stays `accepting`, is resumed by `ReviewRecoveryJob`, and the accepting user is recorded in the same statement that moves the status (`claimDecision`). |
| H2 check-then-act with `ReviewService` | `ContainerMapper::lockShared` takes the row lock at submit; the open-review check is repeated inside the transaction (handshake with `ReviewService`, which writes `approving` before it swaps the file); `withdraw` re-checks the package slot inside its own transaction. |
| H3 not all-or-nothing | Four steps: pre-flight, staged copies, swap by rename, one database commit for all revisions, containers, items and the package. Test: a tampered file blocks the whole package and nothing is published. |
| H4 lease without loss detection, no compare-and-set | `lease()` returns a token that is renewed per item; a run that loses it stops without writing (`LeaseLostException`); the final commit is conditional on the package (`claim`) and on each item (`markPublished`). |
| H5 submit racing an edit | `delete()` and `submit()` now claim the package row (`draft → draft` / `draft → submitted`); `delete()` also calls `assertWorkflow` (L6). |
| M1 half-published copy readable | The copy goes to `_STAGING/pkg<id>/` (not shared) and is moved into place by rename; the folder is removed after the commit. |
| M2 archive copy not compared | `ReviewService::archivePrevious` and `PackageService::archivePreviousPublished` compare the copy's hash with the verified one and delete the copy and throw on a mismatch. |
| M3 Oracle composite unique index | `open_container` (single nullable column, single-column unique index) replaces `(container_id, open_slot)` for packages. **Not done for reviews** (`Version000502`, already merged): recorded as a known gap for a later migration. |
| M4 N+1 queries | `list()` loads roles, teams and items once; `presentMany()` loads items, containers and teams once; `candidates()` asks for the busy containers in one query. The 200-package cap stays (documented). |
| L1–L4 PDF | The table is 7 pt and `row()` refuses a table wider than the page; padding counts characters; text is normalised to NFC; the Info title is UTF-16BE; the footer is truncated; a warning line is printed when a character had to be replaced by `?`. |
| L5 languages in `error`/transmittal | The transmittal passes the document language to `displayName`. The stored `error` text keeps the language of whoever triggered the run (documented; an error code would be the proper fix). |
| L6 | Done (see H5). |
| L7 identical content | The pre-flight treats "already placed" only when the file in `02_PUBLICADO` is not the current published one; the previous publication is always archived. |
| L8 stale file with another name | The previous published file is removed when its name differs from the new one. |
| L9 separation of duties | Audit events `package.self_authorized` and `package.self_accepted`. Not blocking (ISO 19650 does not forbid it); a project option is a later step. |
| L10 | An integrity mismatch at submit is now 409. The "could not be found" case for legacy-migrated containers is unchanged. |
| L11 tagging after commit | Tagging runs after the commit inside try/log. |
| L12 lost claim at the end | A run that finds the package already `accepted` stops quietly instead of logging a failure. |
