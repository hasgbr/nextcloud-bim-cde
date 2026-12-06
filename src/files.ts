/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Integração com o app Files: aba "CDE" na barra lateral (etapa 1.8) e a ação "Abrir no
 * visualizador BIM" (etapa 2.5). Carregado pelo evento `LoadSidebar`. O componente da aba só é
 * baixado quando ela é aberta pela primeira vez (`onInit`).
 */
import { mdiCubeOutline } from '@mdi/js'
import { FileType, registerFileAction, registerSidebarTab } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { canOpenInViewer, viewerPath } from './files/viewerEntry.ts'

const TAG_NAME = 'bimcde-files-sidebar-tab'

registerSidebarTab({
	id: 'bimcde',
	displayName: t('bimcde', 'CDE'),
	iconSvgInline: `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="${mdiCubeOutline}"/></svg>`,
	order: 50,
	tagName: TAG_NAME,
	onInit: async () => {
		const { defineSidebarElement } = await import('./files/element.ts')
		defineSidebarElement(TAG_NAME)
	},
})

const ICON = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="currentColor" d="${mdiCubeOutline}"/></svg>`

// "Abrir no visualizador BIM": IFC, PDF e imagens dentro de uma obra, em nova aba
registerFileAction({
	id: 'bimcde-open-viewer',
	displayName: () => t('bimcde', 'Open in BIM viewer'),
	iconSvgInline: () => ICON,
	order: 50,
	enabled: ({ nodes }) => nodes.length === 1
		&& nodes[0].type === FileType.File
		&& canOpenInViewer(nodes[0].path, nodes[0].basename),
	exec: async ({ nodes }) => {
		const fileId = nodes[0].fileid
		if (fileId === undefined) {
			return false
		}
		window.open(generateUrl(viewerPath([fileId])), '_blank', 'noopener')
		return null
	},
})
