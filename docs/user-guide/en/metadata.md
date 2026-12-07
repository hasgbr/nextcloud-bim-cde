# Metadata exchange

The **Metadata** tab lets you take the project's document register out as a spreadsheet and, for the administrator, bring edited metadata back. It is the manual way of exchanging metadata between CDEs described in ABNT PR 1015.

## Exporting the register
Press **Export CSV** or **Export XLSX**. The file lists every container you can see: ID, title, description, team, state, revision, suitability code and label, classification, dates, size, SHA-256 checksum and path.

- Readers see only what is published; everyone else sees Shared and Published containers of all teams, and the Work in progress of their own team.
- State names and revision codes use the language of the **project documents**, not your own, so the same register looks the same for everybody (for example `C01` in a Portuguese project, `S01` in an English one).

## Importing metadata (administrator)
1. Export the register, edit the **Title**, **Description**, **Suitability code** or **Classification** columns and save the file as CSV or XLSX. Do not change the container ID.
2. Under **Import metadata**, choose the file. The page shows a **simulation**: for each line, what will change (old → new), what is unchanged and what has an error. Nothing is saved yet.
3. If there are no errors, press **Apply import**. **A single error stops the whole import**: fix the lines named in the table and choose the file again.

What to know:
- Containers are matched by ID. A line whose ID does not exist is an error: this tool never creates containers.
- A column that is not in the file is left as it is; an **empty cell clears** the field.
- State, revision, checksum, size, path and dates are only for reading. If you edit them, they are ignored.
- The suitability code must exist in the project and fit the container state (for example, *For coordination* for a Shared container). The classification must be in the project's table when one was imported.
- If a container is waiting for a review decision, approving it later overwrites the metadata with the ones sent for review. Import after the decision.
- The tab is read-only for everyone but the administrator, and nothing can be imported after the project is closed.

## Problems
- *"A required column is missing from the file: Container ID."* Keep the first column of the exported file.
- *"There is no container … in this project."* Check the ID or whether the line came from another project.
- *"The suitability code … does not exist or does not apply to this container."* Use the code (second suitability column), not the label.
