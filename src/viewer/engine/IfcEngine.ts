/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Encapsula o That Open Engine (`@thatopen/components`) para o visualizador 3D.
 *
 * Etapa 2.1: só monta o mundo (cena, câmera e renderizador) e configura os dois recursos que
 * precisam de URL local: o worker de fragments e o WASM do web-ifc. Os dois vêm de `js/vendor/`
 * (mesma origem); as opções padrão da biblioteca baixariam de `unpkg.com`, o que a CSP do
 * Nextcloud bloqueia e que vazaria o uso a terceiros (ver `docs/research/thatopen.md` §3 e §4).
 *
 * Etapa 2.2: `loadFile` abre um IFC pelo fluxo de `modelLoader` (cache de fragments no servidor
 * primeiro; sem cache, converte o IFC no navegador e guarda o resultado para as próximas vezes).
 */
import type { FragmentsModel } from '@thatopen/fragments'
import type { LoadOptions, LoadResult, ModelOps } from './modelLoader.ts'

import * as OBC from '@thatopen/components'
import { fileApi } from '../services/fileApi.ts'
import { loadModel } from './modelLoader.ts'

export interface IfcEngineOptions {
	/** URL base (sem barra final) de `js/vendor/`, servida pelo próprio app. */
	assetBase: string
}

export class IfcEngine {
	private readonly components = new OBC.Components()
	private world: OBC.SimpleWorld<OBC.SimpleScene, OBC.OrthoPerspectiveCamera, OBC.SimpleRenderer> | null = null
	private disposed = false

	constructor(private readonly options: IfcEngineOptions) {}

	/** URL do worker de fragments (mesma origem). */
	get workerUrl(): string {
		return `${this.options.assetBase}/fragments-worker.mjs`
	}

	/** Pasta com o `web-ifc.wasm` (mesma origem, com barra final como o web-ifc espera). */
	get wasmPath(): string {
		return `${this.options.assetBase}/web-ifc/`
	}

	/**
	 * Cria o mundo 3D no contêiner e prepara o worker e o WASM locais.
	 *
	 * @param container elemento que recebe o `<canvas>`
	 */
	async init(container: HTMLElement): Promise<void> {
		const worlds = this.components.get(OBC.Worlds)
		const world = worlds.create<OBC.SimpleScene, OBC.OrthoPerspectiveCamera, OBC.SimpleRenderer>()
		world.scene = new OBC.SimpleScene(this.components)
		world.scene.setup()
		world.renderer = new OBC.SimpleRenderer(this.components, container)
		world.camera = new OBC.OrthoPerspectiveCamera(this.components)
		this.world = world
		this.components.init()

		const fragments = this.components.get(OBC.FragmentsManager)
		fragments.init(this.workerUrl)
		// todo modelo que entra na lista (vindo do cache ou da conversão) vai para a cena
		fragments.list.onItemSet.add(({ value: model }) => {
			model.useCamera(world.camera.three)
			world.scene.three.add(model.object)
			void fragments.core.update(true)
		})
		fragments.list.onItemDeleted.add(() => {
			void fragments.core.update(true)
		})
		// os fragments carregam tiles conforme a câmera: reavaliar quando ela se mexe
		world.camera.controls.addEventListener('update', () => {
			void fragments.core.update()
		})

		const loader = this.components.get(OBC.IfcLoader)
		await loader.setup({
			autoSetWasm: false,
			wasm: { path: this.wasmPath, absolute: true },
		})
	}

	/**
	 * Abre um IFC do Nextcloud no visualizador.
	 *
	 * @param fileId id do arquivo (o servidor só entrega o que o usuário enxerga)
	 * @param options progresso e opção de ignorar o cache
	 * @throws {Error} se o modelo não pôde ser carregado
	 */
	async loadFile(fileId: number, options: LoadOptions = {}): Promise<LoadResult> {
		const world = this.requireWorld()
		const fragments = this.components.get(OBC.FragmentsManager)
		const modelId = String(fileId)
		// reabrir o mesmo arquivo (ex.: "recarregar do original") troca o modelo em vez de duplicá-lo
		await this.unload(fileId)

		const ops: ModelOps = {
			loadFragments: async (buffer, id, onProgress) => {
				await fragments.core.load(buffer, {
					modelId: id,
					camera: world.camera.three,
					onProgress: (event) => onProgress(event.progress),
				})
			},
			convertIfc: async (bytes, id) => {
				const loader = this.components.get(OBC.IfcLoader)
				const model = await loader.load(bytes, true, id)
				return { exportFragments: () => model.getBuffer(false) }
			},
		}
		const result = await loadModel(fileId, ops, fileApi, options)
		this.frame(fragments.list.get(modelId))
		return result
	}

	/**
	 * Remove um modelo da cena e libera a memória dele.
	 *
	 * @param fileId id do arquivo
	 */
	async unload(fileId: number): Promise<void> {
		const fragments = this.components.get(OBC.FragmentsManager)
		const modelId = String(fileId)
		const model = fragments.list.get(modelId)
		if (model) {
			this.world?.scene.three.remove(model.object)
			await fragments.core.disposeModel(modelId)
		}
	}

	/** Ids dos arquivos carregados no momento. */
	get loadedIds(): number[] {
		return [...this.components.get(OBC.FragmentsManager).list.keys()].map(Number)
	}

	/**
	 * Enquadra a câmera no modelo recém-carregado.
	 *
	 * @param model modelo a enquadrar (ignorado se ainda não existe)
	 */
	private frame(model: FragmentsModel | undefined): void {
		const box = model?.box
		if (box && !box.isEmpty()) {
			void this.world?.camera.controls.fitToBox(box, true)
		}
	}

	private requireWorld(): OBC.SimpleWorld<OBC.SimpleScene, OBC.OrthoPerspectiveCamera, OBC.SimpleRenderer> {
		if (!this.world || this.disposed) {
			throw new Error('IfcEngine: init() não foi chamado')
		}
		return this.world
	}

	/** Libera o WebGL, o worker e os listeners. Seguro chamar mais de uma vez. */
	dispose(): void {
		if (this.disposed) {
			return
		}
		this.disposed = true
		this.world?.dispose()
		this.world = null
		this.components.dispose()
	}
}
