/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Integração com o app Files: aba "CDE" na barra lateral (etapa 1.8). Carregado pelo evento
 * `LoadSidebar`. O componente só é baixado quando a aba é aberta pela primeira vez (`onInit`).
 */
import { mdiCubeOutline } from '@mdi/js'
import { registerSidebarTab } from '@nextcloud/files'
import { t } from '@nextcloud/l10n'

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
