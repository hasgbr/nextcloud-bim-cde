# Delivery plan (TIDP and MIDP)

The **Deliveries** tab lists what each team has to deliver and when. Each line is a **deliverable**: the planned container ID (the file name without extension), a title, the team, a milestone, a due date, the person responsible and the **target state** (*Shared* or *Published*). The master plan (MIDP) is the whole list; the team plan (TIDP) is the part of one team.

## Who sees and who edits
- The administrator, the lead supplier and the appointing party see the whole plan. Team leaders and members see only their own teams. Readers do not see the tab.
- The administrator and the lead supplier edit any team; a team leader edits only their own team. Everyone else reads.

## When is an item delivered?
You never mark an item as delivered. It becomes **Delivered** by itself when a container **of the same team** with that ID reaches the target state: *Shared* when the team leader approves it, *Published* when the appointing party accepts the package. The date shown is the day it first got there, and it is marked *late* if that was after the due date. An item that is not delivered and whose due date has passed is **Overdue**; the others are **Pending**.

The cards at the top and the table by milestone compare what was planned with what was delivered.

## Adding and changing items
1. Press **Add deliverable**, fill in the **Container ID**, **Title**, **Team** and **Target state** (milestone, due date and responsible are optional) and **Save**.
2. The ID must follow the project's file name convention (see *File names*); otherwise the message says which field is wrong.
3. Use **Edit** or **Remove** on a line. The same ID can be planned once for *Shared* and once for *Published*, but not twice for the same state.

## Exporting
**Export CSV** and **Export XLSX** download the plan you see (the file name ends in `-MIDP`, or `-TIDP-<team>` when you filter by team). The column names follow your language.

## Importing a spreadsheet
1. Export the plan, edit it (or add lines) in your spreadsheet and save it as CSV or XLSX. CSV with comma or semicolon both work.
2. Under **Import from a spreadsheet**, choose the file. The page shows a **simulation**: for each line, whether it will be created, updated, unchanged or has an error. Nothing is saved yet.
3. If there are no errors, press **Apply import**. **A single error stops the whole import**: fix the lines named in the table and choose the file again.

Tips: lines are matched by *Container ID* + *Target state*. Dates are written `YYYY-MM-DD` (`DD/MM/YYYY` also works). Leave the *Target state* empty for *Shared*. If the date column comes out as a number, save the cells as text or use CSV. The columns *Status* and *Delivered on* are ignored on import.

## Problems
- *"The container ID does not follow the naming convention…"* Fix the ID or ask the administrator to adjust the convention.
- *"You cannot change items of another team."* A team leader can only import lines of their own team.
- *"There is already a deliverable for … with this target state."* Edit the existing line instead.
