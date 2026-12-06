# Review: end of phase 3 (BCF issues), N3, adversarial

Scope: everything in phase 3 that had no adversarial review before. That covers 3.1 (migration, entities, mappers),
3.3 (issues UI), 3.5 (PDF markups) and 3.6 (`.bcfzip` export), plus cross-cutting checks of every BCF route and
release readiness for v0.3.

Steps 3.2, 3.4 and 3.7 were already reviewed (`review-3.2.md`, `review-3.4.md`, `review-3.7.md`) and are not
repeated here. Their fixes were spot-checked only where they touch the areas above.

No code was changed. Some claims were checked with small PHP scripts in a scratch directory (PHP 8.3, libxml2
2.9.14, the official BCF XSDs in `tests/contract/bcf-xsd/`). Each finding says whether it is **verified** (run, or
traced end to end in code) or **unverified**.

## Verdict

**Do not tag v0.3 as is.** Nothing is high severity. Authorization is sound on every route: role check, project
scoping of every GUID, CSRF everywhere except the snapshot GET. OData input cannot reach SQL. The UI never
interprets user text as HTML.

Two findings are cheap to fix and should be fixed before tagging:

- **F1:** values the API accepts overflow `varchar(32)` columns. On PostgreSQL or MySQL this gives a 500. The
  `priority` part was already reported in the 3.7 review and is still open.
- **F2:** the snapshot of a PDF markup is served to members who cannot see the PDF. The code hides the markup data
  itself, so this contradicts the app's own rule.

Two medium findings can ship in 0.3 as documented known issues, but should be scheduled for 0.3.1:

- **F3:** export memory is unbounded, so any member can make a project's export fail.
- **F4:** deleting a comment or viewpoint leaves no trace in the history or the audit log.

The remaining items are low or informational. The installable package itself is fine: `info.xml` is 0.3.0, the
migrations are guarded with `hasTable`, and pt_BR l10n is complete (0 strings missing; verified by a script).

---

## Findings

### F1. MEDIUM: Values the API accepts do not fit the columns (500 on PostgreSQL or MySQL)
Verified by code.

| Column (`Version000200…`) | Length | Validation that accepts more |
|---|---|---|
| `bimcde_topics.topic_type` (`:44`) | 32 | `BcfAccess::saveExtensions` (`BcfAccess.php:100`) allows list values of up to **64** characters. `TopicService::fields` (`:440`) and the import's `pick()` accept any list value |
| `bimcde_topics.topic_status` (`:45`) | 32 | same as above |
| `bimcde_topics.priority` (`:47`) | 32 | same list rule (64). `TopicService::fields` (`:451`) also accepts **any** string of up to 64 characters when the project's priority list is empty |

**Impact:**
- A project admin can save a type, status or priority of 33 to 64 characters. After that, every create or update
  that uses it fails with "Unexpected error" (500). On PostgreSQL the error is `value too long for type character
  varying(32)`, and strict MySQL also rejects it.
- The same happens on import.
- SQLite silently stores the value, so the test suite does not catch this.
- The priority mismatch was reported as INFO in `review-3.7.md` §12 and is still open.

**Every other string column was checked and fits:**
- `title` 255 (`mb_strlen` ≤ 255)
- `stage` 64
- `assigned_to`, authors and `created_by` 64 (uid, or `bcf:` plus text truncated to 64)
- `server_assigned_id` 48 (code ≤ 16 + `-` + seq ≤ 10)
- `filename` 255 (NC names ≤ 250)
- `reference` 1024 (`mb_substr` 1024)
- `ifc_project` 255
- `url` 2000
- `kind` 8
- `snapshot_path` 512
- `topic_events.type` 48 (constants)
- Labels, descriptions and comments live in JSON or TEXT columns.

**Fix (cheapest, no migration):**
- Change the `saveExtensions` regex to `{1,32}` for `topic_type`, `topic_status` and `priority` (keep 64 for
  `stage` and `topic_label`).
- Change the free-text priority limit in `TopicService::fields` to 32.
- Make the importer's free-text priority path use the same limit.

**Alternative:** add `Version000300…` to widen the three columns to 64. Version000200 is immutable.

Add a server test on PostgreSQL or MySQL, or a unit test asserting that every validator limit is ≤ its column
length.

### F2. MEDIUM: The PDF markup snapshot reaches members who cannot see the PDF (and goes into the export)
Verified by code.

**Where it happens:**
- `ViewpointService::present` (`ViewpointService.php:199-206`) replaces `pdf_markup` with
  `{file_id: null, visible: false}` when the reader cannot see the PDF.
- But `BcfSerializer::viewpoint` still emits `snapshot`. `ViewpointService::snapshot` (`:160-165`) serves the image
  with only `policy()` + `find()`, and no file visibility check.
- For a PDF viewpoint, that image is a crop of the PDF page rendered at up to 800 px with the markup on it
  (`PdfViewer::snapshotOf`, `src/viewer/pdf/PdfViewer.ts:217`, and `pdfPage.ts:62`).
- `IssueDetail.vue:86-90` and `IssuesPanel.ts:230` display it.
- `BcfExportService::export` (`:76-83`) copies it into the `.bcfzip`.

**Impact:** any non-reader member sees part of a document from another team's WIP, a sensitive area, or the
uploader's personal storage. The app hides the file name, id and markup data precisely so that this does not
happen (`review-3.2.md` #8, `docs/api.md` last line). The 3D snapshot of a WIP model has the same property, but
there it is the accepted design ("an issue may cite the WIP"). For PDFs the code itself states the opposite intent.

**Fix:**
- In `present()`, also drop `snapshot` when the PDF is not visible.
- In `snapshot()`, for `kind === pdf`, return 404 unless `visibleFile($uid, file_id)` succeeds.
- The export inherits both through the services.
- Add a test with two users: one who sees the PDF and one who does not.
- If 3D snapshots of invisible models should also be hidden, decide that explicitly and record it in
  `docs/bcf-model.md`.

### F3. MEDIUM: Export memory is unbounded, so one member can make the project's export fail
Verified by measurement and by trace.

**What stays in memory:**
- `BcfExportService::export` (`:58-102`) builds `$entries` for **all** topics before writing anything: full decoded
  viewpoints (components included), every comment, files and references.
- `BcfZipWriter` then calls `addFromString` for every XML. `ZipArchive` keeps each string in PHP memory until
  `close()`. I measured this: 50 × 1 MB `addFromString` calls means +50 MB that stays allocated until close. So
  the class comment ("as imagens entram por arquivo … para não manter todas na memória") holds for images only.

**Measured:** one viewpoint with 12 000 selected components (≈ 456 KB of JSON, under the 512 KB cap) decodes to
about 5.8 MB of PHP arrays. 30 viewpoints come to **175 MB for a single topic**.

**Attack:** any non-reader member can create 30 such viewpoints on a few topics (60 creates/min), or post 500 ×
10 000-character comments per topic (120/min). After that, every "export all" of the project dies with a PHP
memory-limit fatal, which shows up as a generic 500. The rate limit is 10 exports/min per user with no concurrency
cap, so several members exporting at once multiply the cost.

The 5000-topic cap does not bound memory, because the per-topic size is unbounded in practice. Temporary disk use
can also be large: every snapshot is copied to a temp file, up to 4 MB × 30 per topic.

**Fix:**
- Process topic by topic: load, write and free each one.
- Write each `markup.bcf` / `.bcfv` to a temp file and `addFile` it, instead of `addFromString`.
- Optionally reopen the archive every N topics.
- Set an overall byte budget, for example 512 MB of uncompressed content. Above it, return 400 "narrow the filter".
- Hold a per-user lock so only one export runs at a time.
- Bigger exports can later move to a background job that writes into the user's files.

### F4. MEDIUM: Comment and viewpoint deletion leave no history event and no audit row; comment edits lose the original text
Verified by code.

**Where it happens:**
- `CommentService::delete` (`CommentService.php:131-138`) only calls `$this->comments->delete($c)`.
- `ViewpointService::delete` (`ViewpointService.php:171-192`) does the same, plus the snapshot.
- Neither writes a `topic_events` row or an `AuditService::log`.
- `CommentService::update` writes `comment_updated` with `value: null`. The previous text is overwritten and lost.
- By contrast, topic creation and topic deletion are audited, and status, assignee and field edits are events.

**Impact:**
- A `lead` or `admin` can delete other people's comments, and an author can delete or rewrite their own after
  the fact. No trace remains.
- In a CDE this is the record of a coordination decision (ISO 19650 audit trail). The `comment_added` event stays,
  so the history shows "added a comment" that no longer exists, with no explanation.

**Fix:**
- Add events `comment_deleted` (with `comment_guid` and the author) and `viewpoint_deleted` (with `viewpoint_guid`
  and `kind`).
- Add `audit->log(... 'comment.deleted' ...)` when the deleter is not the author.
- On edit, store the previous text in the event value (or a hash of it, if size matters).
- Add labels to `issueLabels.ts:eventLabel` and pt_BR strings.

### F5. LOW: The export can produce XML that the BCF 3.0 XSD rejects
Verified by running `BcfXml::markup` against `tests/contract/bcf-xsd/3.0/markup.xsd`.

**Cause:**
- `TopicService` validates with `trim($title) === ''` and `CommentService` with `trim($text) === ''`.
- `trim` does not remove control characters other than `\0\t\n\r\x0B`.
- `BcfXml::text()` (`BcfXml.php:202-204`) then strips control characters.

**Results:**
- A title `"\u0001"` produces `<Title></Title>`.
- A comment `"\u0002\u0003"` produces `<Comment></Comment>`.
- A description of only whitespace (`"   \n"`, stored as is) is invalid after whitespace collapse.
- A label `" "` is invalid the same way. It is accepted when the label list is empty, and `saveExtensions` allows
  spaces in list values.

Each case fails with `minLength` on `NonEmptyOrBlankString`. Strict BCF tools may reject the whole archive, and one
member can trigger it for every export of the project.

**Fix:**
- In `BcfXml::optional` and in the `Title`/`Comment`/`Label` writers, apply `text()` then `trim()`.
- Skip optional elements that end up empty. For required ones, use a placeholder such as `(untitled)` or `-`.
- On input, reject titles, comments and labels that are empty after removing control characters, and trim labels
  and list values.

Related, unverified on a live database: a NUL byte inside a title or comment (`"a\u0000b"` passes validation) makes
PostgreSQL fail the insert ("invalid byte sequence 0x00"). The user gets a 500. Strip or reject `\0` in the
validators.

### F6. LOW: BCF 2.1 export marks URL document references as internal
Verified by code.

`BcfXml.php:261-266` always writes `isExternal="false"`, even when `ReferencedDocument` is an `https://` URL. In 2.1,
`false` means "a file inside the topic folder", so other tools look for a zip entry named after the URL.

**Fix:** write `isExternal="true"` when the reference has a URL.

### F7. LOW: Export limit off by one, and the PDF document name can be the wrong text
Verified by code.

**Off by one:** `BcfExportService.php:60-69`. With exactly 5000 matching topics, the tenth page is full (500), so the
`count >= MAX_TOPICS` check throws. `docs/api.md` says "até 5000".

**Fix:** after a full page, peek one more row (`top = 1`) before failing, or throw only when
`count > MAX_TOPICS`.

**Document name:** `BcfZipWriter::documentName` (`:235-242`) uses the reference's `description` as the document
name. When the user gave the reference a description, that text is not the file name. After the 3.7 fix #9, the
importer then refuses to relink the markup, because the name no longer matches.

**Fix:** always use `visibleFile(...)->getName()` for `document`. Keep the description separate.

### F8. LOW: BCF routes do not enforce "closed project is read-only"
Verified by code.

No service under `lib/Service/Bcf/` checks `Project::getStatus()`. Only the UI hides the buttons
(`IssuesTab.vue:canCreate`, `IssueDetail.vue:canComment`, `canMove`). PLANO §7 says a closed project becomes
read-only.

Today no code path sets `STATUS_CLOSED` (only a direct DB edit can), so the risk is latent. It should be fixed now
so that phase 5 does not have to remember it.

**Fix:** in `BcfAccess` add `assertWritable(Project)` and call it from every create, update, delete, import and
`saveExtensions` path. A closed project should return 400 or 409 with a translated message, as
`ProjectService::getActiveProject` does.

### F9. LOW: The issues UI silently shows at most 500 issues
Verified by code.

`bcf.ts:241-245` requests `$top: 500` once, with no `$skip` paging and no indication when more exist. Search,
board and counts work on that subset only. A project with more than 500 issues looks like it lost the oldest ones;
the list is ordered by creation date descending.

**Fix:** page until a page is shorter than `$top`, or show "showing the 500 most recent; refine the filter", and
send the title search to the server as a filter (`title` is not a `contains` field today, so add one, or keep it
client-side with the warning).

### F10. LOW: Admin list changes are not audited, and the documented invariant is not enforced
Verified by code.

`BcfAccess::saveExtensions` (`:88-123`) writes no audit row. Its docblock says status and type lists "precisam
continuar a conter os códigos padrão usados pela interface", but the code only refuses an empty list. An admin can
remove `open` or `closed`. The UI copes, since it shows raw codes and adds the current value, but the docblock
promise is false.

**Fix:** audit `bcf.extensions_changed` with the before and after lists. Either enforce the default codes or fix the
comment.

### F11. LOW: Missing index for the reverse direction of related topics
Verified by code.

`RelatedTopicMapper::findAnyDirection` and `deleteAnyDirection` filter on `topic_guid OR related_guid`. Only
`(topic_guid, related_guid)` is indexed (`Version000200…:126`), so the `related_guid` side is a full scan. Every
topic GET runs it.

**Fix:** in the next migration, add an index on `related_guid`. Optionally add indexes on `topic_files.file_id` and
`doc_refs.file_id` for the future file-deletion cleanup.

### F12. INFO
- **Docs mismatches:**
  - `docs/api.md` §"Pontos de vista" says snapshot "máx. 5 MB"; the code allows 4 000 000 bytes
    (`SnapshotStore::MAX_BYTES`).
  - The last line of `docs/api.md` shows invisible files as `{"file_id": 905, "visible": false}`; since the 3.2
    fix they come out as `{"file_id": null, "visible": false}`.
  - The export button tooltip ("Exports the issues in the filter") ignores the free-text search box. Only the status
    and assignee filters are sent.
- **Mentions:** `CommentText.vue:8` looks up `names[s.mention]` on a plain object. `@constructor` or `@__proto__`
  renders `function Object() { [native code] }` or `{}`. This is cosmetic, not an injection. Use
  `Object.hasOwn(names, s.mention)` or a `Map`.
- **Board a11y:** the status `<select>` in the board (`IssuesTab.vue`) calls `move()` on `change`. On some
  browsers, arrow keys on a closed select fire `change` per keypress, so a keyboard user moves the issue through
  every status, and each move is a PUT plus an event. Use an explicit "Move" button, or commit on blur/Enter.
- **No UI to delete a viewpoint:** the API exists (`DELETE …/viewpoints/{guid}`), but nothing in `src/` calls it.
  There is also no UI for `extensions` PUT, files, document references or related topics after creation. This is
  acceptable for 0.3 but should be documented in the user guide.
- **`extensions` GET** has no `UserRateLimit` (every other route has one). It is cheap, so this is harmless.
- **Accepted risks, already recorded:**
  - Uid reuse after account deletion (R-19): a new account with the same uid that becomes a member inherits
    authorship rights over old topics and comments, and stays the assignee of old topics.
  - Snapshots live in a single flat `IAppData` folder and are not removed when the app is removed (NC never drops
    app data).
- **Export time:** about 10 to 20 queries per topic, plus one `getFirstNodeById` per linked file and PDF. 5000
  topics is roughly 100 k queries, which is acceptable within NC's execution limits. F3's fix (per-topic
  streaming) does not change this.

---

## Checked and found OK

- **Authorization on every route of `BcfController`** (all 23):
  - `run()` resolves the project. Unknown project, non-member and reader get the same 403.
  - Every service method starts with `BcfAccess::policy()`.
  - Every topic GUID goes through `TopicService::find($project, $guid)`, which returns 404 for a GUID of another
    project.
  - Comments and viewpoints are re-checked against the topic GUID (`CommentService::find`,
    `ViewpointService::find`). `CommentService::viewpoint` refuses a viewpoint of another topic.
  - `setRelated` resolves each target inside the project. `relatedOf` hides links whose other end is not in the
    project.
  - No IDOR path from project A to project B was found, including through export (`list`/`get` per project) and
    the snapshot route.
- **CSRF:** only `snapshot` has `NoCSRFRequired`. It is a side-effect-free GET. It still requires a session, a
  non-reader role, project scoping of topic and viewpoint, and a rate limit (240/min). It returns only image bytes,
  typed by magic bytes, with `nosniff`, `CSP: default-src 'none'; sandbox` and `private, no-cache`. Export is a GET
  but requires the token (sent by `@nextcloud/axios`). Every mutating route requires CSRF.
- **Rate limits** are present on every route except `extensions` GET (F12).
- **Errors:** client messages are generic and translated. `Invalid query: %s` and `Invalid viewpoint: %s` only echo
  fixed validator strings. Unexpected exceptions are logged server-side only.
- **OData:**
  - Field names come from a closed list. `$orderby` uses the same list, at most 3 fields, with an `id`
    tie-breaker, so paging is stable even when imported topics share a creation second.
  - Values are always bound parameters. `or`/`not` are refused outside quotes, quotes and parentheses are balanced,
    and there are length and clause caps.
  - Dates use a strict regex plus `getLastErrors`.
  - Labels are filtered in PHP over GUID and labels only, with a 20 000 cap.
- **Policy matrix (`BcfPolicy`)** matches `docs/api.md`:
  - A status-only change is judged on the fields that actually changed (a resend of identical values is allowed).
  - The `authorization` block is consistent with server checks. The UI uses it (`canEditAll` = `update` plus
    author or manager, matching `canEditTopic`), and delete is shown only to `admin`.
- **Cascade on topic delete:** viewpoints, comments, files, doc refs, related links (both directions) and events go
  in one transaction. Snapshots are removed after commit, and `topic.deleted` is audited. Projects cannot be
  deleted (`deleteRows` only runs as creation compensation, before any topic exists), so there is no project-level
  orphan path today. When project deletion is added, it must also clear the eight `bimcde_*` BCF tables and the
  snapshots.
- **Migration:** `hasTable` guards make it idempotent on disable/enable. Index names are ≤ 27 characters. The
  uniques are `guid` on topics, comments and viewpoints, `(project_id, seq)`, the related pair, and one extension
  row per project. Topic event history is insert-only through the mapper, except on full topic deletion
  (documented in `docs/bcf-model.md`).
- **XSS (UI):**
  - No `v-html`, `innerHTML` or `insertAdjacentHTML` anywhere in `src/`.
  - Comments render through `CommentText.vue` as text nodes.
  - Mentions are only styled spans, and `decodeEditorText` reverses `NcRichContenteditable`'s entity encoding
    before storage (stored as plain text).
  - PDF markup text uses `textContent` inside SVG (`markupSvg.ts:93`), and attributes are numeric or fixed.
  - Document-reference URLs are restricted to `https?://` with no quotes or angle brackets, and the UI does not
    render them as links.
  - The snapshot `<img>` uses an app-generated URL with encoded GUIDs.
- **PDF markups (3.5):**
  - `pdfMarkup` validates `file_id` > 0, page 1 to 10 000, rect inside 0..1 with positive size, ≤ 200 shapes ×
    ≤ 500 points, a fixed set of types, 500-character text, `RRGGBB` color, and a 512 KB total size.
  - `file_id` must be a file the **creator** can read (`visibleFile` through the user folder, READ bit).
  - For other readers the id and markup are hidden when they cannot see the file (but see F2 for the snapshot).
  - The viewer reopens a markup only on the same `file_id`.
- **Export (3.6):**
  - It only uses the same services as the API, so it carries the same filters and visibility rules.
  - Invisible files and document references are dropped. Invisible PDF markups go out without id or data (see F2).
  - Zip entry names are built only from validated lowercase GUIDs plus fixed extensions. The download name is the
    project code (`[A-Z0-9-]`).
  - XML is written with `XMLWriter`, which escapes text and attributes, and control characters are stripped.
  - Temp files come from `ITempManager` and are cleaned at request shutdown, after the `StreamResponse` is sent.
  - The export is audited (`bcf.exported` with version and count).
  - With the provided fixtures it validates against the official XSDs (apart from F5).
- **l10n:** every `t('bimcde', …)` / `n(…)` in `src/` and every `->t(…)` in `lib/` has a pt_BR entry (script check,
  0 missing).
- **Release package:** `info.xml` is version 0.3.0, NC 35, PHP 8.3 to 8.5. Both migrations are present and guarded,
  and the CHANGELOG has a 0.3.0 entry.
