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
 * A carga de arquivos (`loadFile`) e o cache de fragments entram na etapa 2.2.
 */
import * as OBC from '@thatopen/components'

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

		const loader = this.components.get(OBC.IfcLoader)
		await loader.setup({
			autoSetWasm: false,
			wasm: { path: this.wasmPath, absolute: true },
		})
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
