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
import type { OrthographicCamera, PerspectiveCamera } from 'three'
import type { LoadOptions, LoadResult, ModelOps } from './modelLoader.ts'
import type { EngineContext } from './tools/context.ts'
import type { ElementProperties, RawItem } from './tools/properties.ts'
import type { SpatialNode, TreeNode } from './tools/tree.ts'
import type { ViewPreset } from './tools/viewPresets.ts'

import { t } from '@nextcloud/l10n'
import * as OBC from '@thatopen/components'
import { Box3, Vector3 } from 'three'
import { fileApi } from '../services/fileApi.ts'
import { loadModel } from './modelLoader.ts'
import { Emitter } from './tools/context.ts'
import { Measure } from './tools/Measure.ts'
import { toElementProperties } from './tools/properties.ts'
import { Sections } from './tools/Sections.ts'
import { Selection } from './tools/Selection.ts'
import { buildTree, collectLocalIds } from './tools/tree.ts'
import { placeCamera } from './tools/viewPresets.ts'

export interface IfcEngineOptions {
	/** URL base (sem barra final) de `js/vendor/`, servida pelo próprio app. */
	assetBase: string
}

export class IfcEngine {
	private readonly components = new OBC.Components()
	private world: OBC.SimpleWorld<OBC.SimpleScene, OBC.OrthoPerspectiveCamera, OBC.SimpleRenderer> | null = null
	private disposed = false

	/** Seleção, destaque e visibilidade dos itens (disponível depois de `init`). */
	selection!: Selection
	/** Planos de corte. */
	sections!: Sections
	/** Medições de distância, área e volume. */
	measure!: Measure
	/** Avisa quando a lista de modelos carregados muda. */
	readonly onModels = new Emitter<number[]>()
	/**
	 * Avisa (com o id do arquivo) quando um modelo terminou de carregar e já responde consultas.
	 * `onModels` dispara antes, quando o modelo entra na lista, e nessa hora o worker ainda não
	 * o conhece: consultar a estrutura ali dá "Model not found".
	 */
	readonly onReady = new Emitter<number>()
	/** Modelos que o worker já conhece (só desses se pode consultar árvore e propriedades). */
	private readonly ready = new Set<string>()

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
		this.selection = new Selection(this.context)
		this.sections = new Sections(this.context)
		this.measure = new Measure(this.context, () => {
			const box = this.bounds
			return box.isEmpty() ? 1 : box.getSize(new Vector3()).length()
		})

		const fragments = this.components.get(OBC.FragmentsManager)
		fragments.init(this.workerUrl)
		// todo modelo que entra na lista (vindo do cache ou da conversão) vai para a cena
		fragments.list.onItemSet.add(({ value: model }) => {
			model.useCamera(world.camera.three)
			this.sections.attach(model)
			world.scene.three.add(model.object)
			void fragments.core.update(true)
			this.onModels.emit(this.loadedIds)
		})
		fragments.list.onItemDeleted.add(() => {
			void fragments.core.update(true)
			this.onModels.emit(this.loadedIds)
		})
		// ao alternar perspectiva/ortográfica a câmera muda: os modelos precisam da nova
		world.camera.projection.onChanged.add((camera: PerspectiveCamera | OrthographicCamera) => {
			for (const model of fragments.list.values()) {
				model.useCamera(camera)
			}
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
		this.ready.add(String(fileId))
		this.onReady.emit(fileId)
		if (fragments.list.size === 1) {
			// primeiro modelo: vista isométrica, que mostra volume (a câmera padrão olha de frente)
			void this.setView('iso')
		} else {
			// modelos federados: enquadra o conjunto, não só o que acabou de entrar
			void this.fitAll()
		}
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
		this.ready.delete(modelId)
		if (model) {
			this.world?.scene.three.remove(model.object)
			await fragments.core.disposeModel(modelId)
			this.selection.forget(modelId)
		}
	}

	/** Visão do motor para as ferramentas (ver `EngineContext`). */
	get context(): EngineContext {
		return {
			models: () => this.components.get(OBC.FragmentsManager).list as unknown as Map<string, FragmentsModel>,
			camera: () => this.requireWorld().camera.three,
			canvas: () => this.requireWorld().renderer!.three.domElement,
			scene: () => this.requireWorld().scene.three,
			renderer: () => this.requireWorld().renderer!.three,
			refresh: () => void this.components.get(OBC.FragmentsManager).core.update(true),
		}
	}

	/** Caixa que envolve todos os modelos carregados (vazia se não há nenhum). */
	get bounds(): Box3 {
		const box = new Box3()
		for (const model of this.components.get(OBC.FragmentsManager).list.values()) {
			box.union(model.box)
		}
		return box
	}

	/** Enquadra todos os modelos carregados. */
	async fitAll(): Promise<void> {
		const box = this.bounds
		if (!box.isEmpty()) {
			await this.requireWorld().camera.controls.fitToBox(box, true, this.fitPadding(box))
		}
	}

	/**
	 * Folga em volta do modelo ao enquadrar: um pouco em todos os lados e mais à direita, onde o
	 * painel lateral cobre o canvas.
	 *
	 * @param box caixa que será enquadrada
	 * @return opções de padding do `fitToBox` (unidades do mundo)
	 */
	private fitPadding(box: Box3): { paddingLeft: number, paddingRight: number, paddingTop: number, paddingBottom: number } {
		const diagonal = box.getSize(new Vector3()).length()
		const width = this.requireWorld().renderer?.three.domElement.clientWidth || 1
		const panel = Math.min(0.45, 400 / width)
		const base = diagonal * 0.05
		return { paddingLeft: base, paddingRight: base + diagonal * panel * 0.5, paddingTop: base, paddingBottom: base }
	}

	/**
	 * Põe a câmera numa vista predefinida, enquadrando os modelos.
	 *
	 * @param preset vista desejada
	 */
	async setView(preset: ViewPreset): Promise<void> {
		const box = this.bounds
		if (box.isEmpty()) {
			return
		}
		const { camera } = this.requireWorld()
		const { position, target } = placeCamera(box, preset)
		await camera.controls.setLookAt(position.x, position.y, position.z, target.x, target.y, target.z, true)
		await camera.controls.fitToBox(box, true, this.fitPadding(box))
	}

	/** Projeção atual da câmera. */
	get projection(): 'Perspective' | 'Orthographic' {
		return this.requireWorld().camera.projection.current
	}

	/** Alterna entre perspectiva e ortográfica. */
	async toggleProjection(): Promise<void> {
		await this.requireWorld().camera.projection.toggle()
	}

	/**
	 * Propriedades de um item: atributos do IFC, GlobalId e Psets.
	 *
	 * @param modelId modelo do item
	 * @param localId id local do item
	 * @return propriedades prontas para o painel, ou null se o item não existe
	 */
	async getProperties(modelId: string, localId: number): Promise<ElementProperties | null> {
		const model = this.components.get(OBC.FragmentsManager).list.get(modelId)
		if (!model) {
			return null
		}
		const [item] = await model.getItemsData([localId], {
			attributesDefault: true,
			relationsDefault: { attributes: true, relations: false },
			// os Psets ficam na relação IsDefinedBy; as propriedades vêm em HasProperties / Quantities
			relations: { IsDefinedBy: { attributes: true, relations: true } },
		})
		return item ? toElementProperties(item as unknown as RawItem, { yes: t('bimcde', 'Yes'), no: t('bimcde', 'No') }) : null
	}

	/**
	 * Árvore espacial de um modelo (projeto › terreno › edifício › pavimento › elementos).
	 *
	 * @param modelId modelo
	 * @return árvore com nomes e ids com geometria, ou null se o modelo não existe
	 */
	async getTree(modelId: string): Promise<TreeNode | null> {
		const model = this.components.get(OBC.FragmentsManager).list.get(modelId)
		if (!model) {
			return null
		}
		const structure = await model.getSpatialStructure() as unknown as SpatialNode
		const geometry = new Set(await model.getItemsIdsWithGeometry())
		const names = new Map<number, string>()
		const ids = collectLocalIds(structure)
		// em lotes, para não montar uma resposta gigante de uma vez em modelos grandes
		for (let i = 0; i < ids.length; i += 5000) {
			const chunk = ids.slice(i, i + 5000)
			const items = await model.getItemsData(chunk, { attributesDefault: false, attributes: ['Name'], relationsDefault: { attributes: false, relations: false } })
			items.forEach((item, index) => {
				const name = (item as unknown as RawItem).Name as { value?: unknown } | undefined
				if (typeof name?.value === 'string' && name.value !== '') {
					names.set(chunk[index], name.value)
				}
			})
		}
		return buildTree(structure, names, geometry, modelId)
	}

	/** Ids dos arquivos que o worker já pode responder (carregados e prontos). */
	get readyIds(): number[] {
		return this.loadedIds.filter((id) => this.ready.has(String(id)))
	}

	/** Ids dos arquivos carregados no momento. */
	get loadedIds(): number[] {
		return [...this.components.get(OBC.FragmentsManager).list.keys()].map(Number)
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
