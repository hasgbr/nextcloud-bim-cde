# Issues

Issues (BCF "topics") record problems, questions and requests about the project: a clash between a beam and a
conduit, a missing dimension, a request for information. Each project has its own list. The examples use
fictitious data (project `OBR1`, users `arq1` and `ele1`).

Open a project and choose the **Issues** tab. Readers do not see it: issues are for the people who produce and
coordinate information.

![New issue](../../test-reports/img/3.3-en-new.png)

## List and board

- **List** shows number, title, status, type, priority, assignee and due date. Click the title to open the issue.
- **Board** shows one column per status. Use the "Move to" selector of a card to change its status (only where you
  are allowed to).
- Filter by status or assignee, switch on **Assigned to me**, or search by title or number (`OBR1-0007`).

![Board](../../test-reports/img/3.3-en-board.png)

## Creating an issue

**New issue** asks for a title (required), description, type, priority, assignee and due date. The number
(`OBR1-0001`, `OBR1-0002`…) is assigned by the server and never changes. Every role except Reader can create issues.

## Who can change what

| You are | You can |
|---|---|
| the author, a lead appointed party or a CDE administrator | edit every field |
| the assignee | change the **status** only |
| any participant except Reader | comment and add viewpoints |
| a CDE administrator | delete the issue |

Fields you cannot change appear disabled. The server checks every action again, so a hidden button is never the only
protection.

## Comments and mentions

Write a comment and press **Post comment** (or Ctrl+Enter). Type `@` and a name to mention a participant. Comments are
plain text: HTML you type is shown as typed. You can edit your own comments; leads and administrators can delete them.

![Comment with a mention](../../test-reports/img/3.3-pt-comment.png)

## History

The **History** section lists who created the issue, changed its status or assignee, commented or added viewpoints,
with date and time. It cannot be edited.

## Linked files and viewpoints

Viewpoint snapshots appear in the issue. Click a 3D snapshot to open the viewer on that view (it needs an IFC model
linked to the issue that you are allowed to see). Create 3D viewpoints in the viewer, in the **Issues** tab of its side
panel (see the viewer guide). Markups on PDF pages are made in the PDF viewer; click their thumbnail to open the
PDF on the marked page.

## Exporting to BCF

**Export BCF 3.0** and **Export BCF 2.1** (above the list) download the project's issues as a `.bcfzip` file that
other BIM tools can open. The export respects the filters of the list (status, assignee) and only carries what you
are allowed to see. It includes titles, descriptions, status, priority, labels, due dates, comments, linked files,
and the 3D viewpoints (camera, selected elements, visibility, colours, sections) with their pictures.

![Export buttons](../../test-reports/img/3.6-exportar.png)

Things to know:

- People appear in the file by **e-mail address** (or by user name, if the account has no e-mail), as BCF expects.
- Status, type and priority travel as the project's codes (`open`, `in_progress`, `clash`...); the file lists them
  so the receiving tool shows them as options.
- BCF has no 2D viewpoint. A **PDF markup** goes as its picture, a reference to the PDF (by name) and an extra file,
  `bimcde-pdf-markup.json`, that other tools ignore and this app reads back on import.
- BCF 2.1 limits the camera's field of view to 45–60°; wider views are clamped to that range. Use 3.0 when possible.
- The file does not carry the models or documents themselves, only references to their names.

## Importing from BCF

**Import BCF** (above the list, for everyone who can create issues) reads a `.bcfzip` (or `.bcf`) file exported by another BIM tool or by this app
(BCF 2.0, 2.1 and 3.0 are understood). Choose the file and what to do when an issue **already exists in this project** (same GUID):

- **Skip it** (default): the existing issue stays as it is.
- **Update its fields and add missing comments and viewpoints**: only for issues you may edit; nothing is deleted.
- **Import it again as a new issue**: creates a copy.

When it finishes you get a report: how many issues were created, updated, skipped, refused or failed, plus notes and warnings (for example a status
that is not in the project's list, an assignee who is not a participant, or a viewpoint whose 3D data could not be read). Nothing is lost silently.

![Import report](../../test-reports/img/3.7-importar.png)

Things to know:

- **Authors**: the file carries e-mail addresses. They are matched to project participants only when you are the project administrator or coordinator, or when the e-mail is your own;
  otherwise the name from the file is kept as text (and shown as such), so nobody can appear to have written something they did not. The same goes for the **assignee**.
  Each imported issue has an "imported this issue from a BCF file" entry in its history. Check the report when you import files from outside consultants: the match relies on the e-mail in each person's profile.
- With "Update its fields", only what the file actually contains is changed: if it has no status, type or title (or the value is not in the project's list) the current one is kept, so a closed issue is not reopened by accident.
- Very large imports are cut at fixed limits (50,000 comments, 10,000 viewpoints, 10 minutes); the report says what was left out. Import the same file again with "Skip it" to continue.
- Values that are not in the project's lists (type, status, priority, labels) are adjusted to the closest code or the default, and the report says so. The project's lists are never changed by an import.
- Models and documents are **not** inside a BCF file: linked files appear by name only. A PDF markup written by this app is restored only if you can see that PDF.
- Files that are not safe (zip tricks, XML entities, absurd sizes) are refused with a clear message before anything is saved.

## Notifications

The Nextcloud bell tells you when: an issue is **assigned to you**; the **status** of an issue you created (or that is
assigned to you) changes; someone **comments** on it or **mentions** you (`@your.username`); you are **added** to a
project or your participation is **ended**. The lead appointed party is also told about new issues. You are never
notified of what you did yourself, and readers do not receive issue notifications. The text follows the language of
your profile.

The same events also appear in the **Activity** stream (filter *CDE BIM*) and, if you wish, by **e-mail**. Choose what
you want in *Personal settings › Notifications*: assignments and mentions are e-mailed by default, the other types
(status changes, comments, new issues, participation) only if you turn them on; due-date reminders are e-mailed by default. E-mails are sent as the usual Activity
digest, in the language of your profile.

### Due dates and the dashboard

If an issue assigned to you has a due date, you are warned once when it is 1 to 3 days away, once on the day, and once
when it has passed, up to 7 days late (changing the due date or reassigning the issue re-arms the warnings; closed or
resolved issues are not warned). The
**My issues and tasks** widget on the Nextcloud dashboard lists the open issues assigned to you, overdue ones first,
each with its project, status and due date; click one to open it.

