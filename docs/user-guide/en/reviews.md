# Sending files for review and approval

A file you work on lives in your team's **work in progress** folder. Nobody outside your team sees it. To make it available to the other teams it goes through a review by your own team lead; once approved it becomes **Shared** (code `S01` in English, `C01` in Portuguese).

## What you need
- The file is in your team's work in progress folder (`<Project> – Work in progress – <TEAM>`).
- The file **name** follows the project's convention (see *File names and classification*). A wrong name blocks the submission and the message tells you which field to fix.
- The project is active and uses the ISO structure.

## Sending a file (team members and team leads)
1. In Files, open the file's **details** panel and choose the **CDE** tab.
2. In **Send for review**, pick the **suitability** (for example "For coordination") and, if you want, a title.
3. Press **Send for review**. The content is **frozen** at that moment: if you keep editing the file in your work folder, the review still looks at what you sent.
4. Large files are processed in the background: the request shows "Freezing the file…" (or "Sharing…" when approving) and becomes "Waiting for the decision" when ready.

![CDE tab of a file, with the review submission](../../test-reports/img/5.3-en-sidebar-submit.png)

## Deciding (team leads)
Open the project and choose **Reviews**. The list shows the requests of your team.
- **Download** the frozen file and check it.
- **Approve**: the file becomes **Shared** with the next revision code. The previous shared revision, if any, is moved to the project's archived area before being replaced. You can add a comment.
- **Reject**: the **reason is required**; you may list the changes you ask for. The author is notified and keeps working in the work folder. Nothing shared changes.
- You cannot approve your own submission, unless the project administrator turned on the *allow self-approval* switch (every use is recorded in the audit trail).
- The author or the team lead can **cancel** a request that is still waiting for a decision.

![Reviews waiting for the team lead's decision](../../test-reports/img/5.3-en-reviews-pending.png)

## Taking a shared container back to work (team leads)
In the **Containers** list of the same tab, use **Take back to work in progress**. The shared revision stays visible as history; the container shows the next revision in progress (for example `S02.01`) until it is sent again.

## Seeing a file's history
Open the **CDE** tab of a container file in Files. It shows the ID, state and revision, suitability, classification and title, and a **timeline**: every submission, approval, rejection or take-back, with who did it, when, the comment, the requested changes and the shortened `sha256` with the size. **Open this revision** opens the copy of that revision (the current shared one or the archived one), if you have access. The history is append-only and never edited. Files also get a system tag ("CDE: Shared" and so on) that you can use in the Files search; it cannot be assigned by hand.

![Timeline in the file's CDE tab](../../test-reports/img/5.4-en-sidebar-history.png)

## Who sees what
- Only the owning team (and, for the list of requests, the project administrator) sees the requests. The file in review is never shared: it is read through the application.
- The **Containers** list shows the revision code in **your** language (`S01` in English, `C01` in Portuguese): it is the same revision.

## Problems
- *"A container with this ID already belongs to another team."* The name is already used by another team: choose a different number.
- *"This container is already in review."* There is already an open request for this name: wait for the decision or cancel it.
- *"The approval could not be completed. Nothing was changed; try again or see the audit."* The request goes back to "Waiting for the decision"; try again, or ask the administrator to check the audit trail.

## The review checklist
When you press **Approve**, the dialog shows the **automatic checks** (file name, metadata, size and checksum, and for IFC files the schema read from the file header) and the **review criteria**, grouped by category (CDE, conformity, continuity, communication, consistency and completeness). Tick the criteria you have verified; the ones marked *required* must be ticked before the button works. If the project only accepts some IFC schemas and the file uses another one, the dialog explains it and approval is blocked: reject the request and ask for a new export. The project administrator chooses the accepted schemas and the criteria in the same tab.

![Approval dialog with the automatic checks and the review criteria](../../test-reports/img/5.7-en-approval-checklist.png)

![Approval blocked by a failed check](../../test-reports/img/5.7-en-approval-blocked.png)

![Checklist settings for the administrator](../../test-reports/img/5.7-en-checklist-settings.png)

