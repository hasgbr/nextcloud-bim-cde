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
import { bcf } from '../services/bcf.ts'
import { IfcEngine } from './engine/IfcEngine.ts'
import { IssuesPanel } from './ui/IssuesPanel.ts'
import { StatusBar } from './ui/StatusBar.ts'
import { ViewerUi } from './ui/ViewerUi.ts'
import { ViewpointService } from './viewpoints/ViewpointService.ts'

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
 * Câmera atual em texto (posição e direção, 3 casas): gancho dos testes e2e, que comparam a câmera
 * gravada num ponto de vista com a restaurada depois.
 *
 * @param engine motor 3D
 */
function cameraText(engine: IfcEngine): string {
	const c = engine.cameraState()
	const r = (v: number): number => Math.round(v * 1000) / 1000
	return JSON.stringify({ p: c.position.toArray().map(r), d: c.direction.toArray().map(r), u: c.up.toArray().map(r), k: c.projection })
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

		// o código da obra pode vir só do contexto do arquivo: o painel consulta `project` quando precisa
		let project = state.project
		const viewpoints = new ViewpointService(engine)
		const issues = new IssuesPanel({
			adapter: {
				kind: '3d',
				capture: () => viewpoints.capture(),
				apply: async (vp) => (await viewpoints.apply(vp as never)).warnings,
				links: () => ({ files: engine.loadedIds.map((id) => ({ file_id: id })) }),
			},
			project: () => project,
			onOpened: (warnings) => {
				root.dataset.viewpointWarnings = String(warnings.length)
				root.dataset.cameraOpened = cameraText(engine)
			},
			onCaptured: () => {
				root.dataset.cameraCaptured = cameraText(engine)
			},
		})
		const ui = new ViewerUi(root, engine, {
			issues,
			onLoad: (fileId) => open(fileId),
			onUnload: async (fileId) => {
				await engine.unload(fileId)
				root.dataset.models = String(engine.loadedIds.length)
			},
		})
		// a lista de modelos da obra não bloqueia a abertura dos arquivos pedidos
		const projectReady = projectOf(state).then((code) => {
			project = code
			void ui.models.load(code)
			void issues.load()
			return code
		})
		let toOpen = files
		if (toOpen.length === 0 && state.issue) {
			// link de apontamento sem arquivos: abre os modelos IFC a que o apontamento se refere
			try {
				const code = await projectReady
				const topic = await bcf.topic(code, state.issue)
				toOpen = (topic.files ?? []).filter((f) => f.file_id !== null && f.visible && /\.ifc$/i.test(f.filename ?? '')).map((f) => f.file_id as number)
			} catch {
				toOpen = []
			}
		}
		for (const fileId of toOpen) {
			await open(fileId)
		}
		// link vindo de um apontamento: reproduz o ponto de vista com os modelos já carregados
		if (state.issue) {
			await projectReady
			ui.select('issues')
			await issues.open(state.issue, state.viewpoint || undefined)
			root.dataset.viewpointOpened = state.viewpoint || '1'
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
