/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Página do visualizador de PDF e imagens. Carregada sob demanda por `viewer.ts`; não inclui
 * three.js nem That Open.
 */
import type { PdfSource } from './pdf/PdfViewer.ts'
import type { ViewerState } from './state.ts'

import { PdfViewer } from './pdf/PdfViewer.ts'
import { fileApi } from './services/fileApi.ts'

/**
 * Inicia o visualizador de PDF/imagem.
 *
 * @param root contêiner da página
 * @param state estado inicial da página
 * @param sources arquivos a abrir (o primeiro é o principal; um segundo PDF habilita a comparação)
 * @param kind tipo do primeiro arquivo
 */
export function startPdfViewer(root: HTMLElement, state: ViewerState, sources: PdfSource[], kind: 'pdf' | 'image'): void {
	const viewer = new PdfViewer(root, { assetBase: state.assetBase, files: fileApi })
	root.dataset.state = 'ready'
	void viewer.open(sources, kind)
	window.addEventListener('pagehide', () => viewer.dispose())
}
