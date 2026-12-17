# Projects

This guide explains the projects screen: creating a project, adding teams and members, checking
permissions and reading the audit log. The examples use fictitious data (project `OBR1`, team
`ELE`, users `gestor1` and `ele1`).

> Whoever is not a CDE administrator of a project sees only the tabs they can use. The rules for
> each screen are in [`docs/api.md`](../../api.md) and [`docs/permissions.md`](../../permissions.md).

## Create a project

The **New project** button only shows for people who can create projects: Nextcloud administrators
and members of a group listed in the `project_creators` setting (see the administrator guide).

The wizard has five steps:

1. **Details:** code (2 to 16 uppercase letters, digits or hyphens), name and description.
2. **Structure:** shows the folders that will be created from the template.
3. **Teams:** the project's teams, with code and name. An extra team (for example, `MEC`) can be created together with the project.
4. **Members:** who joins the project and with which role.
5. **Review:** a summary before creating.

![Wizard step Details](../../test-reports/img/1.7-pt-wizard-dados.png)

Creating a project calls the API in sequence. If one call fails in the middle, the interface takes
you to the project and tells you what was not completed.

The person who creates the project joins it as **CDE administrator**.

## Teams

The **Teams** tab lists the project's teams. In an ISO project, only the project administrator sees
the form to add a team. A legacy project does not accept new teams.

![Wizard step Teams](../../test-reports/img/1.7-pt-wizard-equipes.png)

## Members

The **Members** tab shows the table of active memberships. Use the **Show ended memberships** option
to see the history (only administrators see these rows).

- **Add:** the form searches Nextcloud accounts and groups. Choose the role and, for team roles, the team.
  The Nextcloud search never shows your own account; to join a team, use **Add myself** (or type
  your name: the app puts your account on top, marked "You"). Disabled accounts do not show up in the search.
- **End:** asks for a mandatory reason (for example, "end of contract"). The membership is not
  deleted; it stays in the history. The **last** administrator membership of the project cannot be
  ended: add another administrator first. Disabled accounts do not count as administrators.

![Members tab](../../test-reports/img/1.7-pt-membros.png)

## Permissions and access simulator

The **Permissions** tab depends on the project type:

- **ISO project:** a matrix of role × area. Each cell shows what the role can do in that area,
  according to the shares created by the app itself. The **project administrator** changes the
  cells that have a list (no access, read, read and write). Management and Reference change at
  once. Shared, Published, Archived and the work in progress of the other teams show a warning,
  and the change only applies after ticking "I understand the risks" and confirming: write access
  there lets people change files outside the ISO 19650 review workflow. Every change goes to the
  audit trail. Some cells are fixed: the administrator always writes in Management and Reference,
  a team always writes in its own work in progress and everyone but readers always reads the
  project areas. The granted write access shows in the area's own mount (for example
  `OBR1 – Gestão`).
- **Administrator of one project only:** the "CDE administrator" role applies only to the project
  where it was given. To make someone administer only `OBR1`, add the person in the **Members**
  tab of `OBR1` with that role. Being a Nextcloud administrator gives no role in any project.
- **Legacy project:** lists the mask rules. The administrator can add and remove rules.

The matrix is a scrollable region; it receives keyboard focus.

![Permissions tab](../../test-reports/img/1.7-pt-permissoes.png)

The **access simulator** answers "what can this person do on this path, and why?". Choose a path
inside the project and, if you are an administrator, a person. The screen shows:

- the effective permission that Nextcloud gives to that item;
- the memberships and groups that explain the permission.

For people who are not administrators, the simulator only shows items the person can see.

## Audit

The **Audit** tab is for administrators only. Entries appear from the most recent to the oldest,
50 per page.

The CSV export includes all entries, in pages of 200. The file has a BOM (so accents open correctly
in Excel). Cells that start with `=`, `+`, `-` or `@` are neutralized so that they do not run as
formulas when the file is opened.

![Audit tab](../../test-reports/img/1.7-pt-auditoria.png)

A project seen by a regular participant (not an administrator) does not show the add-member form
or the Audit tab:

![View of a regular participant](../../test-reports/img/1.7-pt-ele1.png)

## CDE tab in the Files app

In the Files app, select a file, open the sidebar and choose the **CDE** tab. It shows where the
file is in the CDE:

- **Project:** the project name, with a link to its page.
- **Area:** the CDE area where the file is (for example, Work in progress, Shared, Published,
  Archived, Reference or Management). In a legacy project, the area is Legacy project.
- **Team:** the task team, when the file is in a team's folder.
- **Your role:** your role in the project.
- **Your access:** whether you can only read the file or also change it.

A file outside a project (for example, in a personal folder) shows **Outside a CDE project**.

The tab only shows what you can already see. If the file is in the WIP of another team, the
response is the same as for a file that does not exist, and the tab does not reveal the content.
The tab only queries the server while it is open. It does not change anything: the permissions
stay as they are.

![CDE tab in the Files app](../../test-reports/img/1.8-en-sidebar.png)

## Project trash

The **Project trash** tab, on the project page, shows the items deleted from the WIP. It exists only in ISO projects.

Who sees what:

- **Project administrator:** the whole WIP.
- **Team lead:** only what is inside the WIP folder of their own team.
- **Other roles:** do not see the tab, and the API responds 403.

The list is paginated and shows the name, the folder, the date and who deleted the item.

### Restore an item

- Only items at the root of the trash can be restored. A file inside a deleted folder does not appear separately: restore the whole folder.
- Click **Restore**. The interface reports that the request was accepted, but the restore happens later, through the server queue. It is not immediate.
- The parent folder is recreated inside the WIP if it has disappeared.
- The restore **never overwrites**. If an item with the same name already exists, the restored one comes back as "name (restored).ext" and both stay in the project.
- You receive a notification (bell) when the restore finishes, whether it succeeded or failed.
- A closed project does not allow restores.
- The tab does not delete anything permanently.

### Limitations

- The restore depends on the server's system cron. If cron does not run, the request stays in the queue until the administrator resolves it.
- The restored item comes back with the service account as the author of the action in the Nextcloud Activity. The person who requested the restore appears in the project audit trail.
- Whoever deletes an item in the WIP also keeps a copy in their own personal trash bin, as with any Nextcloud folder. That copy stays even after the person leaves the team.
- Moving an item from the WIP out of the project (for example, to a personal folder) does not go through the trash: the item disappears from the project without being kept there for restore.
- There is no limit on mass deletion of folders in this version.
