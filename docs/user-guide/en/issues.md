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
panel (see the viewer guide). Markups on PDF pages come with the next releases.
