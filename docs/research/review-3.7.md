# Review 3.7 — `.bcfzip` import (N3, adversarial)

Scope: `lib/Bcf/Import/*`, `lib/Service/Bcf/BcfImportService.php`, `BcfController::import`, and the supporting
services, tests and frontend listed in the task. Branch `etapa/3.7-importar-bcfzip`. No code was changed.
Some claims were checked with small PHP scripts in a scratch directory (PHP 8.3.6, libxml2 2.9.14, bundled libzip).
Each finding says whether it was **verified** (run or traced end to end in code) or is **unverified**.

## Verdict

The design is sound. Nothing is extracted to disk, authorization is checked before parsing, cross-project GUIDs
are remapped, and the UI renders everything as text. **Do not merge yet.** One finding is high: the zip and XML
limits can be bypassed, which allows a denial of service that ties up a PHP worker for hours. Three medium
findings break stated rules: the DOCTYPE check can be bypassed, `overwrite` silently resets fields, and related
links are written to topics the importer may not edit. A fourth medium finding concerns e-mail trust in author
mapping.

---

## Findings

### 1. HIGH: Archive and XML limits can be bypassed, allowing a CPU/memory DoS by any non-reader member
- `lib/Bcf/Import/BcfPackage.php:141-149` (limits use the *declared* `size`/`comp_size`)
- `BcfPackage.php:93` (only the per-read cap uses actual bytes)
- `BcfReader.php:83-103, 302-308` (the same entry is re-read and re-parsed for each viewpoint)
- `BcfReader.php:579-586` (an XPath child scan for each field)
- `BcfReader.php:537-546` (all components are walked before the 20 000 cap)

**Verified:**
- I patched a zip so that a 50 MB entry declares `size=1000`. `statIndex` reports 1000, so the ratio check
  (`size > RATIO_FLOOR`) and `MAX_TOTAL_UNCOMPRESSED` never fire. `getFromIndex($i, 20MB+1)` still decompresses
  20 MB+1.
- So the "1 GiB total" limit is not enforced. Only the per-read caps hold (20 MB per XML read, 4 MB per
  snapshot, 5 MB per JSON read).

**Measured cost:**
- A 20 MB `markup.bcf` whose `Topic` has about 1.1 M children (`<Labels>a</Labels>` repeated) parses in 0.3 s.
- Each `text()` lookup (`./*[local-name()="X"]`) then costs about 0.16 s. `topic()` does about 20 of these plus
  one sub-query for each `Labels` node, so roughly 4 s or more of CPU per markup.

**Attack:**
- A crafted archive holds 5 000 such markups, each compressing to about 20 KB with a declared size that lies.
  The archive is about 100 MB, under the 256 MB cap.
- That gives on the order of 5 h of CPU per request. Each of the 30 viewpoint references per topic can point to
  the same 20 MB `.bcfv` (re-read and re-parsed every time), multiplying the cost further.
- Even with honest headers (≤1 GiB declared), 50 topics × 30 references to one 20 MB `.bcfv` each comes to
  about 1 h.
- The rate limit is 5 requests/min per user, with no concurrency limit, and NC allows long execution times. A
  single participant can occupy all PHP-FPM workers.
- Writing is also O(rows) queries. 5 000 × 500 comments means about 7.5 M statements (`findByGuid` + insert +
  event insert per comment).

**Fix:**
- Keep a per-import budget of bytes actually decompressed (sum of `strlen` of every read, e.g. ≤ 256 MB). Reject
  when an entry yields more than its declared `size`.
- Parse each `.bcfv` and snapshot entry once (cache by entry name).
- Cap the child count before XPath. Check `$t->childNodes->length` (e.g. ≤ 5 000) and reject or skip the topic.
  Alternatively, walk the children once in PHP instead of one XPath call per field.
- Cap component nodes while iterating (stop at 20 000).
- Cap totals per import: comments (e.g. 50 000), viewpoints (e.g. 10 000), topics.
- Consider running large imports as a background job, and add a per-user concurrency lock.

### 2. MEDIUM: The DOCTYPE/ENTITY refusal can be bypassed with UTF-16 (or other non-ASCII-compatible encodings)
- `BcfPackage.php:113-117`

**Verified:**
- I wrote a markup in UTF-16LE (with or without a BOM) containing `<!DOCTYPE` and internal entities.
  `stripos($xml, '<!DOCTYPE')` returns false because the bytes are `<\0!\0D\0…`.
- `loadXML` accepts the file (`$doc->doctype->name === 'M'`). A 940-byte input made `Title->textContent`
  1 000 000 bytes long.

**Impact:**
- External entities and external parameter entities were **not** loaded with libxml2 2.9.14 (verified). There
  is no file disclosure in this environment.
- libxml's "entity amplification factor" guard stopped deeper billion-laughs payloads, capping the gain at about
  1 MB per document in my tests.
- So the impact is a broken safety control plus a bounded amplification that adds to finding 1. The behaviour
  depends on the libxml version on the server (unverified on older builds).

**Fix:**
- After `loadXML`, reject when `$doc->doctype !== null`. That check does not depend on encoding.
- Also, before parsing, refuse input whose first bytes are a UTF-16/UTF-32 BOM or NUL-interleaved, and refuse an
  `encoding=` declaration other than UTF-8/ASCII.
- Add a unit test with a UTF-16 payload.

### 3. MEDIUM: `overwrite` silently resets type, status and title when the file omits them
- `BcfImportService.php:275-277`, `pick()` at 358-361; `BcfReader.php:137-141`

**Verified by code:**
- `fields()` always emits `title`, `topic_type` and `topic_status`.
- `pick()` returns the fallback (`comment` / `open` / first list item) when the value is null, and adds no note.
- A missing `Title` becomes `(untitled)`.
- `TopicStatus` and `TopicType` are optional attributes in BCF 2.0/2.1.

**Impact:** an `overwrite` import of a file from a tool that omits them reopens closed issues, changes their
type and can blank out titles. The class doc says "what is missing in the file stays as is". This also bypasses
the normal update rule, under which a `pick` fallback only applies on creation.

**Fix:**
- In the overwrite path, include only fields actually present in the file (pass `$creating` into `fields()`).
- Do not use `(untitled)` on update.
- Add a test that overwrites a closed topic with a file without `TopicStatus`.

### 4. MEDIUM: Related-topic links are written on topics the importer was denied (or skipped)
- `BcfImportService.php:144-146` (`finalGuid` is set whenever `guid !== null`)
- Lines 177-181 (`skipped` and `denied` both return the existing GUID)
- `link()` at 597-628

**Verified by code:** when a topic comes back as `denied` (the importer cannot edit it) or `skipped`, its GUID is
still put in `$finalGuid`. `link()` then inserts `RelatedTopic` rows from that existing topic to any topic of the
project.

The normal API (`TopicService::setRelated` → `editable()`) requires `canEditTopic` on the source topic. A plain
member can therefore attach links to a lead's or another author's topic by importing a file that contains that
topic's GUID plus `RelatedTopics`. The relation is symmetric, so it appears on both topics.

**Fix:**
- Only add `$finalGuid` entries for `created`, `duplicated` and `updated` results.
- In `link()`, also require that the importer could edit the `from` topic.
- Add a test with a `denied` topic that has `RelatedTopics`.

### 5. MEDIUM (conditional): Author and assignee mapping trusts the self-asserted Nextcloud profile e-mail
- `BcfImportService.php:535-557`

`IUserManager::getByEmail` matches the profile `email` setting. Nextcloud lets users change their primary e-mail
without proving they own it, unless an admin disabled that.

**Scenario (unverified on this instance's config):**
- A participant sets their e-mail to an external consultant's address that appears in coordination BCF files.
- When a lead/admin imports such a file, that person's comments and topics are attributed to the participant's
  uid.
- The participant can then **edit** those comments (`canEditComment` checks the author), and the history shows
  them as the author.
- Setting an e-mail that another member already uses makes `count($found) !== 1`, which silently stops
  legitimate mapping.

Assignee mapping is open to every importer, not only managers. It also lets any non-reader member learn which
uid owns a given e-mail among the project participants (minor disclosure).

**Fix:**
- Map only e-mails that the user cannot change themselves, or that are verified (account property
  `verified` / `IAccountManager` scope), or that are recorded in the project membership.
- Alternatively, show a mapping preview that the manager confirms.
- Document the residual risk.

### 6. LOW-MEDIUM: A concurrent `overwrite` import can delete another request's committed snapshot; snapshot writes run inside the DB transaction
- `BcfImportService.php:188` (the "present" check runs outside the transaction)
- Lines 230-233 (the image is written before the row) and 251-254 (it is deleted on rollback)
- `SnapshotStore::save` overwrites an existing file (`SnapshotStore.php:67-68`)

**Traced in code, not executed:**
1. Two overwrite imports of the same file run at the same time (double submit, or two managers).
2. Both prepare viewpoint V as new.
3. B waits on A's row lock for the topic update.
4. After A commits, B writes `V.png` over A's file, and the insert of V fails on `bimcde_vp_guid`.
5. B rolls back and **deletes `V.png`**, so A's committed viewpoint now points to a missing image.

The create path is mostly protected only because the topic insert fails first. Separately, IAppData writes
filecache rows on the same DB connection inside the topic transaction. A rollback removes the cache rows while
the file stays on disk. Whether `delete()` then still finds the file is unverified.

**Fix:**
- In `save()`, refuse to overwrite: if the name exists, pick a new GUID or name.
- Alternatively, store the image under a random name, or write it after `commit()` and delete it only if this
  request created it.
- Do not retry overwrite or viewpoint unique violations with the same GUIDs.

### 7. LOW: A duplicate comment or viewpoint GUID inside one topic makes the whole topic fail, after 6 pointless retries
- `BcfReader.php:252-277, 286-327` (no dedupe within a topic)
- `BcfImportService.php:256-258` (retries any unique violation)

**Verified by code:**
- Two comments, or two viewpoints, with the same GUID both pass `freeGuid` (nothing is in the DB yet). The second
  insert violates the unique index.
- The loop retries 5 times with identical GUIDs, rewriting and deleting up to 30 snapshots each time. The topic
  then ends as `failed`.
- A topic-GUID race with another project is not turned into a new GUID either.

**Fix:**
- Dedupe comment and viewpoint GUIDs per topic in the reader, giving duplicates a fresh GUID plus a warning.
- Retry only when the violation is on `bimcde_top_proj_seq`: re-check `exists($topicGuid)` and the
  comment/viewpoint GUIDs, and on conflict switch to a new GUID.

### 8. LOW: Unbounded strings from the file reach the DB and the response
- `BcfImportService.php:190`: `original_author` (raw `CreationAuthor`, up to about 20 MB) is stored in the
  `imported` event JSON.
- `BcfReader.php:310,317`: warnings embed the raw `<Viewpoint>` and `<Snapshot>` text without truncation (200
  warnings × MBs).
- `BcfReader.php:158-162, 270, 274`: author texts are kept whole in memory (only truncated later).

**Fix:** truncate every free text when reading (e.g. authors to 255, file references to 255). Use
`mb_substr(…, 0, 80)` in warning interpolations.

### 9. LOW: PDF markup name check is skipped when `document` is absent
- `BcfImportService.php:454`

The rule says `file_id` counts only if the importer sees the file **and** its name equals the recorded document
name. With `document` missing or null, any visible `file_id` is accepted. This is no worse than the normal API,
because visibility is still enforced. A foreign `file_id` that happens to collide with a visible local file gets
silently linked to the wrong PDF.

**Fix:** require `document !== null && $node->getName() === $document`.

### 10. LOW: Overwrite audit trail and idempotence
- `BcfImportService.php:205`: overwrite writes a single `updated` event `{source: bcfzip}`. It records no
  changed fields and no `status_updated` / `assigned_to_updated` events, unlike `TopicService::update`.
- Comments without a valid GUID get a random GUID (`:490`). So every re-import with `overwrite` appends them
  again (duplicates).

**Fix:**
- Diff before and after the update as `TopicService::update` does, and emit the same events.
- For GUID-less comments, dedupe by (date, author, text) on overwrite.

### 11. LOW (correctness): One oversized part discards the whole 3D viewpoint, including the camera
- `BcfImportService.php:465-473`; `ViewpointValidator::MAX_COMPONENTS` 20 000, `MAX_JSON_BYTES` 512 000

Real coordination files often carry tens of thousands of visibility exceptions. When `components` exceeds the
cap, or the normalized JSON exceeds 512 KB, the camera, lines and clipping planes are dropped too. The only trace
is the warning "imported without its 3D data".

**Fix:** validate each part separately, then drop components first (with a warning) and keep the camera.

### 12. INFO
- `priority` column is `varchar(32)` (`Version000200…:47`), but import and API accept up to 64 characters when
  the project's priority list is empty. The insert then fails on PostgreSQL/strict MySQL. This is pre-existing,
  not specific to import.
- `BcfReader::date()` (`:606-617`) accepts relative formats (`"now"`, `"next monday"`). Prefer
  `DateTimeImmutable::createFromFormat` with ISO 8601 variants.
- `find()` does not resolve `./` or `//` in `<Viewpoint>`/`<Snapshot>` paths (`BcfReader.php:306,315`). A
  reference like `./snapshot.png` is reported missing.
- BCF 3.0 `ReferenceLinks`, `BimSnippet` and `Bitmaps` are dropped silently. Consider adding a warning.
- `isAssignable` checks active *membership*, not whether the Nextcloud account is enabled, so a disabled account
  can still become an author or assignee.
- Partial imports: topics commit one at a time. A timeout or fatal error during the write phase leaves topics
  saved with no `bcf.imported` audit row and no report. With policy `duplicate`, a user retry creates duplicates.
- Doctrine exceptions logged on topic failure (`:149`) may contain file content as SQL parameters. This is
  acceptable for server logs.

## Test gaps worth adding
- UTF-16 or UTF-32 markup with DOCTYPE (finding 2). A zip whose headers lie about sizes, plus a total-bytes
  budget (finding 1).
- A topic with about 100k children, and a `.bcfv` with more than 20 000 components, to keep cost bounded
  (findings 1 and 11).
- `overwrite` of a closed topic with a file lacking `TopicStatus`/`Title` (finding 3).
- `denied` and `skipped` topics with `RelatedTopics` must not gain links (finding 4).
- Duplicate comment or viewpoint GUIDs within one topic (finding 7). Comments without a GUID re-imported with
  `overwrite` (finding 10).
- PDF markup without `document` (finding 9).
- Two concurrent overwrite imports, so snapshots are not lost (finding 6). Hard to automate; at least a unit test
  that `save()` does not overwrite.

## Checked and found OK
- **Authorization order:** project resolution (`run()`), then `policy()`/`canCreate()` before the zip is opened.
  Readers and outsiders get 403 and missing CSRF gets 412; both covered by tests. The policy value is whitelisted.
- **Upload handling:** `getUploadedFile` plus an `UPLOAD_ERR_*` check, and `is_uploaded_file`. PHP deletes the temp
  file at request end. Nothing else is written to temp. `ZipArchive` is opened `RDONLY` and closed in `__destruct`.
  `#[UserRateLimit(5/60)]` is present (but see finding 1).
- **Zip-slip and name tricks:** nothing is extracted. Names are normalized (`\`→`/`); `..`, absolute paths, drive
  letters and control characters are rejected. Entry references from XML resolve only against the in-memory index,
  so `..` can never match.
  - Case-only duplicates and exact duplicate names are harmless: first wins on case-insensitive lookup, last on
    exact lookup.
  - Symlink entries are read as content only.
  - Encrypted entries read as missing.
  - Non-UTF-8 entry names are converted by libzip (CP437 guess), so the JSON report cannot break (verified).
- **XXE:** with UTF-8 input the DOCTYPE is refused. Even through the UTF-16 bypass, external general and parameter
  entities were not loaded (`LIBXML_NONET`, no `NOENT`/`DTDLOAD`; verified on libxml2 2.9.14).
- **Cross-project isolation:**
  - A topic GUID from another project always gets a new GUID.
  - Comment and viewpoint GUIDs found in another topic get new GUIDs (`freeGuid`).
  - Comment→viewpoint links resolve only within the same imported topic.
  - Snapshot names follow the final GUID, so no file of another project is overwritten outside the race in
    finding 6.
  - `link()` only links topics whose `project_id` matches.
- **Overwrite permission:** requires `canEditTopic` (author, lead or admin) and never deletes rows. Already-present
  comments and viewpoints are not duplicated, and the 30-viewpoint / 500-comment per-topic limits count existing
  rows.
- **Author mapping:** the logic matches the stated rule. The importer must be a manager, or the e-mail must be
  their own. The target must be a non-reader active participant. Otherwise the author is stored as `bcf:<text>`,
  truncated to 64. `bcf:` cannot collide with a Nextcloud uid. The trust issue with the e-mail source is finding 5.
- **Project lists are never modified:** out-of-list values are adjusted and reported. Labels are filtered and capped
  at 20 × 64.
- **Values re-validated before storage:**
  - Document-reference URLs are limited to `http(s)` and 2 000 characters, which prevents `javascript:` URLs.
  - `IfcProject` and IFC GUIDs are regex-checked.
  - Snapshots are type-sniffed (PNG/JPEG) and limited to 4 MB, and served with `nosniff` plus `CSP sandbox`.
  - Viewpoint JSON goes through `ViewpointValidator`.
  - The `file_id` from the zip is never stored for files or doc refs.
- **XSS:** no `v-html` anywhere in `src/`. The report, notes and warnings render through text interpolation. Server
  `l10n->t()` parameters are plain substitution.
- **Information disclosure:** client errors are generic, translated messages. Parser reasons only go to the log,
  and the assignee note is identical for unknown and non-participant e-mails.
- **Transactions:** there is one transaction per topic. Events are written in the same transaction, warnings are
  generated outside the retry loop (no duplicates), and `seq` races are retried against the
  `(project_id, seq)` unique index.
