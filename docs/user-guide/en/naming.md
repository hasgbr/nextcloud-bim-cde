# File names and classification

Every document in a project has a unique **name** that identifies it. The name is made of **fields** separated by a delimiter (for example `OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc`): project, originator, volume, level, type, discipline and number. Each project decides its own fields and accepted codes. The revision (C01, P02…) is **not** part of the name: the name stays the same and the revision is shown next to it.

Open the project and choose **File names**.

## Everyone in the project
- Read the convention: the order of the fields, what each one accepts and an example name.
- **Check a file name**: type or paste a name and press **Check**. The page lists every problem at once ("Field "Type": "XX" is not an accepted code…"), in your language. A name that follows the convention shows a confirmation.
- Search the project's **classification table** by code or description.

## Project administrators
- **Edit the convention**: change the delimiter (`-` or `_`), the labels (Portuguese and English), whether a field is required, and its rule: a list of accepted codes (one per line) **or** a character rule (digits, letters, uppercase letters and digits, letters and digits) with a minimum and maximum length. Use the arrows to reorder fields and **Save convention**. Optional fields can only be left out at the end of a name.
- **Import the classification table** from a CSV file with the columns `code;description` (UTF-8; the first line may be a header). Importing **replaces the whole table**; if any line is wrong, nothing changes and the page tells you which line to fix. The application does not ship a classification table: use the one your project adopts.

Changes to the convention and imports are recorded in the project audit trail. A name is checked when a file is sent for review; a name that does not follow the convention blocks the submission and the message says which field is wrong.
