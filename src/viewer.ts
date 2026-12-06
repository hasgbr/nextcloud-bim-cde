/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Entrada da página do visualizador (`/apps/bimcde/viewer`). Só decide qual visualizador abrir pelo
 * tipo dos arquivos pedidos e o carrega sob demanda: a página de PDF não baixa three.js nem That Open,
 * e a de IFC não baixa o pdf.js. Este bundle também não é carregado fora da página do visualizador.
 */
import type { ViewerState } from './viewer/state.ts'

import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { api } from './services/api.ts'
import { kindOf } from './viewer/fileKind.ts'

import './viewer/viewer.scss'

interface NamedFile {
	id: number
	kind: ReturnType<typeof kindOf>
	name: string
}

/**
 * Nome e tipo de cada arquivo pedido. Se o servidor não responde (arquivo sem acesso, por exemplo),
 * o arquivo é tratado como IFC: o motor 3D mostra o erro da carga com a mensagem própria.
 *
 * @param ids arquivos pedidos
 */
async function describe(ids: number[]): Promise<NamedFile[]> {
	return Promise.all(ids.map(async (id) => {
		try {
			const name = (await api.fileContext(id)).name
			return { id, name, kind: kindOf(name) }
		} catch {
			return { id, name: '', kind: 'ifc' as const }
		}
	}))
}

const root = document.getElementById('bimcde-viewer')
if (root) {
	const state = loadState<ViewerState>('bimcde', 'viewer')
	describe(state.files).then(async (files) => {
		const flat = files.filter((file) => file.kind === 'pdf' || file.kind === 'image')
		const models = files.filter((file) => file.kind === 'ifc' || file.kind === 'unknown')
		if (models.length === 0 && flat.length > 0) {
			const kind = flat[0].kind === 'image' ? 'image' : 'pdf'
			// a comparação precisa de dois PDFs; imagens abrem uma a uma
			const sources = flat.filter((file) => file.kind === kind).slice(0, 2).map((file) => ({ fileId: file.id, name: file.name }))
			const { startPdfViewer } = await import('./viewer/pdfPage.ts')
			startPdfViewer(root, state, sources, kind)
			return
		}
		const { startIfcViewer } = await import('./viewer/ifcPage.ts')
		startIfcViewer(root, state, models.map((file) => file.id))
	}).catch((error: unknown) => {
		root.dataset.state = 'error'
		root.dataset.error = error instanceof Error ? error.message : String(error)
		root.textContent = t('bimcde', 'The viewer could not be started. Reload the page or contact the administrator.')
		root.classList.add('bimcde-viewer--error')
	})
}
