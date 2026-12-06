/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Shape } from './pdf/markupMath.ts'
/**
 * Página do visualizador de PDF e imagens. Carregada sob demanda por `viewer.ts`; não inclui
 * three.js nem That Open.
 */
import type { PdfSource } from './pdf/PdfViewer.ts'
import type { ViewerState } from './state.ts'

import { t } from '@nextcloud/l10n'
import { api } from '../services/api.ts'
import { PdfViewer } from './pdf/PdfViewer.ts'
import { fileApi } from './services/fileApi.ts'
import { h } from './ui/dom.ts'
import { IssuesPanel } from './ui/IssuesPanel.ts'

/**
 * Código da obra: o da URL ou o da obra do arquivo aberto.
 *
 * @param state estado inicial da página
 * @param fileId arquivo principal
 * @return o código, ou '' se o arquivo não pertence a nenhuma obra
 */
async function projectOf(state: ViewerState, fileId: number): Promise<string> {
	if (state.project !== '') {
		return state.project
	}
	try {
		return (await api.fileContext(fileId)).project?.code ?? ''
	} catch {
		return ''
	}
}

/**
 * Painel de apontamentos do PDF: cria apontamentos a partir da marcação e abre as marcações salvas.
 *
 * @param root contêiner da página
 * @param viewer visualizador de PDF
 * @param project código da obra
 * @param state estado inicial (traz o apontamento a abrir, se veio de um link)
 */
async function startIssuesPanel(root: HTMLElement, viewer: PdfViewer, project: string, state: ViewerState): Promise<void> {
	const panel = new IssuesPanel({
		project: () => project,
		adapter: {
			kind: 'pdf',
			capture: async () => {
				const markup = await viewer.captureMarkup()
				if (markup === null) {
					throw new Error(t('bimcde', 'Mark something on the page first.'))
				}
				return {
					warnings: [],
					body: {
						kind: 'pdf',
						pdf_markup: { file_id: viewer.fileId, page: markup.page, rect: markup.rect, shapes: markup.shapes },
						snapshot: { snapshot_type: 'png', snapshot_data: markup.snapshot },
					},
				}
			},
			apply: async (vp) => {
				const markup = vp.pdf_markup as { file_id?: number | null, page: number, shapes: Shape[] } | undefined
				if (!markup || markup.file_id !== viewer.fileId) {
					return [t('bimcde', 'This markup belongs to another file.')]
				}
				viewer.markup.open(markup.page, markup.shapes)
				viewer.showPage(markup.page)
				root.dataset.markupOpened = `${markup.page}:${markup.shapes.length}`
				return []
			},
			links: () => ({ document_references: [{ file_id: viewer.fileId }] }),
		},
	})
	const side = h(
		'aside',
		{ class: 'bimcde-panel bimcde-panel--pdf', attrs: { 'aria-label': t('bimcde', 'Issues') } },
		h('h2', { class: 'bimcde-panel__title', text: t('bimcde', 'Issues') }),
		panel.el,
	)
	root.append(side)
	root.classList.add('bimcde-pdf--with-panel')
	// o painel estreitou a área do documento: refaz o ajuste à largura inicial
	viewer.refitIfAuto()
	await panel.load()
	if (state.issue) {
		await panel.open(state.issue, state.viewpoint || undefined)
	}
}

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
	void viewer.open(sources, kind).then(async () => {
		if (kind !== 'pdf' || root.dataset.pdfState !== 'ready') {
			return
		}
		const project = await projectOf(state, sources[0].fileId)
		if (project !== '') {
			await startIssuesPanel(root, viewer, project, state)
		}
	})
	window.addEventListener('pagehide', () => viewer.dispose())
}
