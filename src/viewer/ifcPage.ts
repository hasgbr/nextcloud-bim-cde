/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Página do visualizador 3D (IFC): motor That Open, ferramentas e painéis. Carregada sob demanda por
 * `viewer.ts`, só quando algum arquivo aberto é IFC (ou nenhum foi pedido).
 */
import type { ViewerState } from './state.ts'

import { t } from '@nextcloud/l10n'
import { api } from '../services/api.ts'
import { IfcEngine } from './engine/IfcEngine.ts'
import { StatusBar } from './ui/StatusBar.ts'
import { ViewerUi } from './ui/ViewerUi.ts'

/**
 * Código da obra: o da URL ou, na falta dele, o da obra do primeiro arquivo aberto.
 *
 * @param state estado inicial da página
 * @return código, ou '' se o arquivo não pertence a nenhuma obra
 */
async function projectOf(state: ViewerState): Promise<string> {
	if (state.project !== '' || state.files.length === 0) {
		return state.project
	}
	try {
		return (await api.fileContext(state.files[0])).project?.code ?? ''
	} catch {
		return ''
	}
}

/**
 * Inicia o visualizador 3D.
 *
 * @param root contêiner da página
 * @param state estado inicial da página
 * @param files IDs dos arquivos IFC a abrir
 */
export function startIfcViewer(root: HTMLElement, state: ViewerState, files: number[]): void {
	const engine = new IfcEngine({ assetBase: state.assetBase })
	root.dataset.state = 'loading'
	engine.init(root).then(async () => {
		root.dataset.state = 'ready'
		// `reload` é atribuído logo abaixo; o botão só é clicável depois da primeira carga
		let reload: () => void = () => {}
		const status = new StatusBar(root, { onReloadOriginal: () => reload() })

		/**
		 * Abre um arquivo e deixa o resultado em atributos `data-*` (usados pelos testes e2e).
		 *
		 * @param fileId id do arquivo (nada acontece se vier vazio)
		 * @param fromOriginal ignora o cache e converte o IFC de novo
		 */
		const open = async (fileId: number | undefined, fromOriginal = false): Promise<void> => {
			if (fileId === undefined) {
				return
			}
			const started = performance.now()
			try {
				const result = await engine.loadFile(fileId, { fromOriginal, onProgress: (p) => status.progress(p) })
				root.dataset.loadMs = String(Math.round(performance.now() - started))
				root.dataset.loadSource = result.source
				root.dataset.models = String(engine.loadedIds.length)
				status.done(result)
				void result.saving.then((saved) => {
					root.dataset.cacheSaved = String(saved)
				})
			} catch (error) {
				root.dataset.modelError = error instanceof Error ? error.message : String(error)
				status.failed()
			}
		}
		reload = () => void open(files[0], true)

		const ui = new ViewerUi(root, engine, {
			onLoad: (fileId) => open(fileId),
			onUnload: async (fileId) => {
				await engine.unload(fileId)
				root.dataset.models = String(engine.loadedIds.length)
			},
		})
		// a lista de modelos da obra não bloqueia a abertura dos arquivos pedidos
		void projectOf(state).then((code) => ui.models.load(code))
		for (const fileId of files) {
			await open(fileId)
		}
	}).catch((error: unknown) => {
		root.dataset.state = 'error'
		// o detalhe técnico fica no atributo (para suporte); a mensagem é a que o usuário lê
		root.dataset.error = error instanceof Error ? error.message : String(error)
		root.textContent = t('bimcde', 'The viewer could not be started. Reload the page or contact the administrator.')
		root.classList.add('bimcde-viewer--error')
	})
	window.addEventListener('pagehide', () => engine.dispose())
}
