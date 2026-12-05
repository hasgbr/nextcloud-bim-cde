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
- **End:** asks for a mandatory reason (for example, "end of contract"). The membership is not
  deleted; it stays in the history.

![Members tab](../../test-reports/img/1.7-pt-membros.png)

## Permissions and access simulator

The **Permissions** tab depends on the project type:

- **ISO project:** a matrix of role × area. Each cell shows what the role can do in that area,
  according to the shares created by the app itself.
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
