# 3D viewer

The viewer opens IFC models of a project in the browser. This guide covers the tools of the 3D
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
