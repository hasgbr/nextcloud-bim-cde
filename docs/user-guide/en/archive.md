# Archive, retention and closing a project

**Archived** is the last state of a container: the file is kept, read-only, together with its full history. This page is for the project administrator; team leaders and the lead supplier can only read the retention table.

## Archiving a container (administrator)
1. Open the project and choose **Archive**.
2. Under **Archive a container**, press **Archive** on the container, optionally give a **reason** and confirm.
3. The app checks the current files against the checksums recorded when they were approved. If one does not match, nothing is archived and the message names the container.
4. The container moves to the archive area and cannot go back into the flow. Its history stays visible in the CDE tab in Files.

A container with a review request or a delivery package still in progress cannot be archived: decide it first.

## Retention period
Set the **retention period** in years (0 for none) and press **Save**. The table lists each archived container with its archive date, the end of retention and whether it is *Within the period*, *Expires soon* (90 days) or *Expired*. The period is only informative: the app warns, and **never deletes anything**.

![Archive tab, with the retention period and the list of archived containers](../../test-reports/img/5.6-en-archive.png)

## Closing the project (administrator)
Closing makes every share **read-only for everyone**, copies the work in progress to the archive area and writes a **final report** (PDF) in the management folder.

1. In **Archive**, check the notes under **Close the project**. Pending review requests and delivery packages must be decided first.
2. Press **Close project**, give a reason if you wish, and confirm. This cannot be undone from the app.
3. If a step could not finish, the project stays closed and the page shows a warning; press **Finish closing** to complete what is missing.

![Closed project: notice in the Archive tab](../../test-reports/img/5.6-en-closed.png)

## Problems
- *"The project cannot be closed yet: …"* Decide the review requests and packages listed.
- *"The file of the container … does not match its recorded checksum. Nothing was archived."* The file was changed outside the application; restore it (versions or backup) and tell the administrator.
- *"The final report could not be created."* Press **Finish closing** again.
