/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createAppConfig } from '@nextcloud/vite-config'

// Cada entrada vira js/bimcde-<nome>.mjs (o prefixo vem do "name" do package.json).
export default createAppConfig({
	main: 'src/main.ts',
	// aba "CDE" da barra lateral do Files (carregada por LoadSidebar)
	files: 'src/files.ts',
}, {
	// Licenças de terceiros agregadas em js/vendor.LICENSE.txt (exigência AGPL/App Store).
	extractLicenseInformation: true,
	thirdPartyLicense: false,
})
