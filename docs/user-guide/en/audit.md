# Audit trail and participation report

The **Audit** tab (project administrator only) lists everything that happened in the project: who did what and when. Each record carries a seal that links it to the previous one, so a record that is changed, moved or deleted afterwards can be detected.

## Checking the integrity
Press **Verify integrity**. A green message says how many records were checked and that the chain is intact. A red message lists the records that fail, with the reason (changed, missing before this one, moved, and so on). If the check fails, do not edit anything and call the system administrator: the runbook explains what to do.

## Exporting the signed trail
**Export signed trail** downloads a JSON file with every record and its seal. **Keep a copy outside the server** (for example at the end of each phase): it is the only way to prove later that records were deleted from the end of the trail. The system administrator can check the file against the database. The server refuses to export a trail that already fails the check. **Export CSV** gives a plain spreadsheet, without seals, for reading.

## Participation report
On the **Members** tab, **Participation report** downloads a CSV with what the person did in the project, what they read (when read auditing was on), what was recorded about their participation and the last records with their seals. Use it when a participation ends. Each report is itself recorded in the trail.

## Read auditing
In a sensitive project the system administrator can also record who opened which file. When it is on, the report shows those readings. Opening the same file again within ten minutes counts once.

## File integrity
Under the trail, the **File integrity** card shows the result of the last check of the files in the controlled areas (shared and published copies): they are compared with the checksum and size recorded when they were approved or accepted. The check runs daily on the server; the card says when it last ran. If it finds a file that was changed, removed or that nobody registered, the card lists the problems, the project administrators get a notification and the container's CDE tab shows a warning. Do not fix the file yourself: call the system administrator, who has a procedure in the runbook.
