# Viewer

The viewer opens IFC models, PDFs and images of a project in the browser. This guide covers the tools of the 3D
viewer (navigation, properties, tree, hide/isolate, sections, measurements and several models at
once). The examples use fictitious data (project `OBR1`, user `arq1`).

Open it at `/apps/bimcde/viewer?project=OBR1&files=<file id>`. The file ids can be separated by
commas to open several models together. Only files you can already see in Nextcloud open; anything
else answers "not found".

![Viewer with the properties panel](../../test-reports/img/2.3-propriedades.png)

## Toolbar

| Button | What it does |
|---|---|
| **Fit to view** | Frames all loaded models. |
| **Views** | Standard views: top, bottom, front, back, left, right and isometric. The first model opens in isometric. |
| **Perspective / Orthographic** | Switches the camera projection. |
| **Hide** / **Isolate** / **Show all** | Hide the selected elements, show only them, or bring everything back. |
| **Distance** / **Area** / **Volume** | Measurements (see below). |

Navigation: drag to orbit, right-drag (or Shift + drag) to pan, scroll to zoom.

## Selecting and reading properties

Click an element to select it (a yellow highlight). **Ctrl** or **Shift** + click adds to the
selection; clicking an empty area clears it. The **Properties** tab shows the name, category,
**GlobalId**, the IFC attributes and the property sets (Psets) of the last element selected.

## Tree

The **Tree** tab shows Project › Site › Building › Storey and, inside each storey, the elements
grouped by type. Click a name to select that branch. The eye hides or shows the whole branch; it
shows a half state when only part of it is hidden.

## Sections

In the **Sections** tab add a **Horizontal cut** (plan view) or a **Vertical cut** along X or Z.
The slider moves the plane and **Keep the other side** flips which side stays visible. You can add
as many sections as you need.

![Horizontal section](../../test-reports/img/2.3-corte.png)

## Issues and viewpoints

When the file belongs to a project, the **Issues** tab lists the project's issues. Type a title and choose
**New issue from this view** to create an issue that remembers what you see: the camera, the selected elements,
what is hidden, the colours and the sections, plus a picture. The issue is linked to the open models.

![Issues panel](../../test-reports/img/3.4-painel.png)

Open an issue in the list and click one of its thumbnails to restore that view; **Add current view** adds another
viewpoint to an issue that already exists. The same thumbnails in the **Issues** tab of the project open the viewer
directly on the saved view. If a viewpoint refers to elements that are not in the loaded models, or to sections that
are not aligned to an axis, the panel says so and restores the rest.

![View restored](../../test-reports/img/3.4-reaberto.png)

## Marking up a PDF

When the PDF belongs to a project, the toolbar has a second group of tools and the **Issues** panel opens beside
the page. Pick a tool and draw on the page:

| Tool | How to use |
|---|---|
| **Pin** | Click where the problem is. |
| **Rectangle**, **Cloud** | Drag a box around the area. |
| **Arrow** | Drag from the tail to the head. |
| **Note** | Type the text in the box next to the button, choose **Note** and click where it goes. |

The colour picker sets the colour of the next shapes; **Undo** removes the last shape and **Clear markup** removes
them all. Marks stay in place when you zoom or rotate the view.

![Marked PDF](../../test-reports/img/3.5-marcacao.png)

Type a title and choose **New issue from this markup**: the issue keeps the page, the shapes, a picture of the
marked area and a reference to the PDF. Open an issue in the panel and click its thumbnail to come back to the
same page with the same marks; the link in the **Issues** tab of the project does the same.

![Issues panel on a PDF](../../test-reports/img/3.5-painel.png)

A markup always belongs to one file: opening it from another PDF shows a notice instead of drawing.
Note that BCF has no 2D viewpoint; when issues are exported (step 3.6) the PDF markup travels as a picture, a
document reference and an extra file.

## Measurements

- **Distance:** click two points on the model.
- **Area:** click the corners (at least three) and press **Finish area**.
- **Volume:** select elements and press **Volume**; the total volume of the selection is shown.

Results are listed in the **Measurements** tab, in meters, square meters and cubic meters. Click
the tool again to turn it off.

![Measurements](../../test-reports/img/2.3-medicao.png)

## Several models (federation)

The **Models** tab lists the IFC models of the project that **you** can see: the Shared and
Published areas and the work in progress of your own team. Tick a model to load it and untick it
to remove it. The tree then shows one branch per model.

![Federation](../../test-reports/img/2.3-federacao.png)

Models of other teams' work in progress never appear in the list.

## PDF and images

When the file you open is a **PDF**, **PNG** or **JPG**, the viewer switches to the document mode
(no 3D engine is loaded). Open it the same way: `/apps/bimcde/viewer?project=OBR1&files=<file id>`.

![PDF viewer](../../test-reports/img/2.4-pdf.png)

| Button | What it does |
|---|---|
| **Thumbnails** | Shows a strip with all pages; click one to go there. |
| **Previous page** / **Next page** / page box | Moves between pages. |
| **Zoom in** / **Zoom out** / **Fit to width** | Zoom from 25% to 500%. The first view fits the page to the width. |
| **Rotate** | Turns the view in 90° steps. The document is not changed. |
| Search box | Type a word and press Enter. Case and accents are ignored ("terreo" finds "TÉRREO"). The viewer jumps to the first page with a match and highlights the text; **Next match** and **Previous match** move through the pages that have it. |

Images open in the same mode with zoom and rotation (no pages or search).

![Search in a PDF](../../test-reports/img/2.4-pdf-busca.png)

## Comparing two revisions

Open two PDFs together (`files=<id of revision 1>,<id of revision 2>`) and a **Compare revisions**
button appears. It shows the current page of both files in one view:

- **Difference:** what is equal turns white and what changed is drawn in black.
- **Overlay:** the second revision over the first, with a slider for its opacity.

![Revision comparison](../../test-reports/img/2.4-comparacao.png)

The comparison scales the second revision to the width of the first one, page by page.

## Opening the viewer

You do not need to type the address:

- **From the Files app:** open the **⋯** menu of an IFC, PDF, PNG or JPG file that is inside a
  project (under the `CDE` folder) and choose **Open in BIM viewer**. It opens in a new tab. The
  option does not appear for other file types or for files outside a project.
- **From the project page:** press **Open federated model**. The viewer opens with the list of
  models you can see in that project (**Models** tab); tick the ones to load together.

![Open in BIM viewer in the Files menu](../../test-reports/img/2.5-acao-files.png)
