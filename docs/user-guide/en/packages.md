# Delivery packages: authorizing and accepting

Once a container is **Shared** it can be delivered. Delivery is decided on the **whole package**, not item by item: the **lead supplier** authorizes and the **appointing party** accepts. Accepting publishes every item (code `P01` and so on); rejecting sends the package back and nothing is published.

## What you need
- The containers are **Shared** (approved in *Reviews*) and not in another package that is still waiting for a decision.
- The project is active and uses the ISO structure.
- Building a package: project administrator, lead supplier, or a team leader (only with the containers of the team they lead).

## Building and sending (administrator, lead supplier, team leader)
1. Open the project and choose **Packages**, then **New package**.
2. Give a **title**, optionally a **milestone**, and tick the containers. A draft can be edited or deleted until it is sent.
3. Press **Submit for authorization**. The app checks every file against the record of its approval and **freezes** the revision, size and checksum of each item. If a file does not match, nothing is sent and the message names the container.
4. The containers in the package are reserved: they cannot be approved again or taken back to work in progress until the package is decided.

## Authorizing (lead supplier)
In **Packages**, press **Authorize** (comment optional) or **Reject** (**reason required**). The decision covers the whole package.

## Accepting (appointing party)
Press **Accept and publish** or **Reject** (**reason required**). Accepting copies each file to the published area as the next published revision, after archiving the previous published one. Large packages are published in the background: the card shows "Being published" and updates when it finishes.

## The report
**Download report (PDF)** is available as soon as the package is sent. It lists each container with its shared and published revisions and its `sha256`, and the decisions with who and when. The report uses the **project documents' language**, so it reads the same whoever downloads it.

## After a rejection
Nothing shared changes. The containers are free again: fix what was asked in the work in progress folder, send it for review as usual and build a new package.

## Who sees what
Administrator and lead supplier see every package; the appointing party sees those that reached its decision; teams see the packages that include their containers. Readers do not see this tab. The history timeline (CDE tab in Files) shows *Authorized*, *Rejected* and *Accepted* with the revision code in **your** language, and opens the current or the archived published copy.

## Problems
- *"The container … is already in another delivery package that has not been decided yet."* Wait for the decision, or reject that package first.
- *"The shared file of the container … does not match its recorded checksum. Nothing was sent."* The file was changed outside the application; restore it (versions or backup) and tell the administrator.
- *"The publication could not be completed yet. The system will try again…"* The package stays in "Being published" and is resumed automatically; if it persists, ask the administrator to check the audit trail.
