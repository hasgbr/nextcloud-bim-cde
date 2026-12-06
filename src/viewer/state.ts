/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Estado inicial da página do visualizador (`PageController::viewer`). */
export interface ViewerState {
	project: string
	files: number[]
	assetBase: string
}
