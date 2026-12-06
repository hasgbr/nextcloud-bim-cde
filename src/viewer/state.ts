/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** Estado inicial da página do visualizador (`PageController::viewer`). */
export interface ViewerState {
	project: string
	files: number[]
	/** GUID do apontamento a abrir ('' se nenhum). */
	issue?: string
	/** GUID do ponto de vista a reproduzir ('' se o primeiro 3D). */
	viewpoint?: string
	assetBase: string
}
