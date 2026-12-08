/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { createAppConfig } from '@nextcloud/vite-config'
import { viteStaticCopy } from 'vite-plugin-static-copy'

// Cada entrada vira js/bimcde-<nome>.mjs (o prefixo vem do "name" do package.json).
export default createAppConfig({
	main: 'src/main.ts',
	// aba "CDE" da barra lateral do Files (carregada por LoadSidebar)
	files: 'src/files.ts',
	// página do visualizador IFC/PDF (etapa 2.1); só esta página carrega three.js e That Open
	viewer: 'src/viewer.ts',
	// Administração › CDE BIM: configuração inicial assistida
	admin: 'src/admin.ts',
}, {
	// Licenças de terceiros agregadas em js/vendor.LICENSE.txt (exigência AGPL/App Store).
	extractLicenseInformation: true,
	thirdPartyLicense: false,
	config: {
		plugins: [
			// Recursos que a That Open e o pdf.js carregam por URL em tempo de execução. Ficam na
			// mesma origem do app (a CSP e a privacidade não permitem CDN): ver docs/research/thatopen.md.
			viteStaticCopy({
				targets: [
					{ src: 'node_modules/@thatopen/fragments/dist/Worker/worker.mjs', dest: 'js/vendor', rename: { stripBase: true, name: 'fragments-worker.mjs' } },
					{ src: 'node_modules/web-ifc/web-ifc.wasm', dest: 'js/vendor/web-ifc', rename: { stripBase: true } },
					{ src: 'node_modules/pdfjs-dist/build/pdf.worker.min.mjs', dest: 'js/vendor', rename: { stripBase: true, name: 'pdf.worker.mjs' } },
					// fontes padrão, CMaps (PDF em CJK) e WASM (JPEG 2000) do pdf.js, lidos por URL
					{ src: 'node_modules/pdfjs-dist/standard_fonts/*', dest: 'js/vendor/pdfjs/standard_fonts', rename: { stripBase: true } },
					{ src: 'node_modules/pdfjs-dist/cmaps/*', dest: 'js/vendor/pdfjs/cmaps', rename: { stripBase: true } },
					{ src: 'node_modules/pdfjs-dist/wasm/*', dest: 'js/vendor/pdfjs/wasm', rename: { stripBase: true } },
				],
			}),
		],
	},
})
