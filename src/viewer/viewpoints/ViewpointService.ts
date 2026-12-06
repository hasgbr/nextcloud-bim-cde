/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Plane } from 'three'
/**
 * Converte o estado do visualizador 3D em um ponto de vista BCF e o contrário (etapa 3.4).
 *
 * Captura: câmera, seleção, visibilidade, cores e cortes, mais uma imagem. Aplicação: o caminho
 * inverso, devolvendo avisos do que não pôde ser reproduzido (modelo não carregado, plano de corte
 * inclinado, componente que não existe). Os componentes são identificados pelo `IfcGuid`, que é o
 * que a BCF usa; o id local do That Open nunca sai do navegador.
 */
import type { IfcEngine } from '../engine/IfcEngine.ts'
import type { ItemMap } from '../engine/tools/context.ts'
import type { BcfClippingPlane, BcfOrthogonal, BcfPerspective } from './bcfSpace.ts'

import { t } from '@nextcloud/l10n'
import { sectionFromPlane } from '../engine/tools/Sections.ts'
import { cameraFromBcf, cameraToBcf, clippingPlaneFromBcf, clippingPlaneToBcf, parseBcfColor, toBcfColor } from './bcfSpace.ts'

/**
 * Orçamento de GUIDs por ponto de vista. O servidor limita o JSON do ponto de vista a 512 kB e
 * cada componente ocupa cerca de 40 bytes; 12000 no total deixa folga para câmera e cortes.
 */
export const MAX_COMPONENTS = 12000

export interface BcfComponent {
	ifc_guid: string
}

export interface BcfViewpointBody {
	perspective_camera?: BcfPerspective
	orthogonal_camera?: BcfOrthogonal
	clipping_planes?: BcfClippingPlane[]
	components?: {
		selection?: BcfComponent[]
		coloring?: Array<{ color: string, components: BcfComponent[] }>
		visibility?: { default_visibility: boolean, exceptions: BcfComponent[], view_setup_hints: Record<string, boolean> }
	}
	snapshot?: { snapshot_type: 'png', snapshot_data: string }
}

export interface CaptureResult {
	body: BcfViewpointBody
	/** Avisos para o usuário (ex.: visibilidade omitida por excesso de componentes). */
	warnings: string[]
}

export interface ApplyResult {
	warnings: string[]
}

/**
 * Lista de itens por modelo → componentes BCF (por IfcGuid).
 *
 * @param engine motor (para converter id local em GUID)
 * @param items itens por modelo
 */
async function toComponents(engine: IfcEngine, items: ItemMap): Promise<BcfComponent[]> {
	const out: BcfComponent[] = []
	for (const [modelId, ids] of items) {
		const guids = await engine.guidsOf(modelId, [...ids])
		for (const guid of guids) {
			if (guid !== null) {
				out.push({ ifc_guid: guid })
			}
		}
	}
	return out
}

/**
 * Componentes BCF → itens por modelo, nos modelos carregados.
 *
 * @param engine motor
 * @param components componentes (por IfcGuid)
 * @return os itens encontrados e quantos GUIDs não existem em nenhum modelo carregado
 */
async function fromComponents(engine: IfcEngine, components: BcfComponent[]): Promise<{ items: ItemMap, missing: number }> {
	const items: ItemMap = new Map()
	const guids = [...new Set(components.map((c) => c.ifc_guid))]
	const found = new Set<string>()
	for (const modelId of engine.readyModelIds) {
		const ids = await engine.localIdsOf(modelId, guids)
		const set = new Set<number>()
		ids.forEach((id, index) => {
			if (id !== null) {
				set.add(id)
				found.add(guids[index])
			}
		})
		if (set.size > 0) {
			items.set(modelId, set)
		}
	}
	return { items, missing: guids.length - found.size }
}

export class ViewpointService {
	constructor(private readonly engine: IfcEngine) {}

	/**
	 * Lê o estado atual do visualizador.
	 *
	 * @param withSnapshot inclui a imagem da tela
	 */
	async capture(withSnapshot = true): Promise<CaptureResult> {
		const { engine } = this
		const warnings: string[] = []
		const base = engine.baseMatrix
		const body: BcfViewpointBody = { ...cameraToBcf(engine.cameraState(), base) }

		if (engine.sections.planes.length > 0) {
			body.clipping_planes = engine.sections.planes.map((p) => clippingPlaneToBcf(p, base))
		}

		const components: NonNullable<BcfViewpointBody['components']> = {}
		const selection = await toComponents(engine, engine.selection.selected)
		if (selection.length > 0) {
			components.selection = selection
		}

		// visibilidade: grava a lista menor (ocultos ou visíveis) como exceção do padrão
		const hidden = await toComponents(engine, engine.selection.hidden)
		if (hidden.length > 0) {
			const total = await engine.totalItemsWithGeometry()
			if (hidden.length <= total / 2) {
				components.visibility = { default_visibility: true, exceptions: hidden, view_setup_hints: {} }
			} else {
				const visible = await toComponents(engine, await engine.visibleItems())
				components.visibility = { default_visibility: false, exceptions: visible, view_setup_hints: {} }
			}
		}

		const coloring: Array<{ color: string, components: BcfComponent[] }> = []
		for (const group of engine.coloring.groups) {
			coloring.push({ color: toBcfColor(group.hex), components: await toComponents(engine, new Map([...group.items].map(([m, ids]) => [m, new Set(ids)]))) })
		}
		if (coloring.length > 0) {
			components.coloring = coloring
		}
		// o servidor recusa o ponto de vista inteiro se o JSON passa do limite: tira o que menos
		// importa (visibilidade, depois cores, depois seleção) e avisa, em vez de perder tudo
		const count = (): number => (components.selection?.length ?? 0) + (components.visibility?.exceptions.length ?? 0)
			+ (components.coloring ?? []).reduce((sum, g) => sum + g.components.length, 0)
		if (components.visibility && count() > MAX_COMPONENTS) {
			delete components.visibility
			warnings.push(t('bimcde', 'Too many hidden elements: the visibility was not saved in this viewpoint.'))
		}
		if (components.coloring && count() > MAX_COMPONENTS) {
			delete components.coloring
			warnings.push(t('bimcde', 'Too many coloured elements: the colours were not saved in this viewpoint.'))
		}
		if (components.selection && count() > MAX_COMPONENTS) {
			delete components.selection
			warnings.push(t('bimcde', 'Too many selected elements: the selection was not saved in this viewpoint.'))
		}
		if (Object.keys(components).length > 0) {
			body.components = components
		}
		if (withSnapshot) {
			body.snapshot = { snapshot_type: 'png', snapshot_data: engine.snapshot() }
		}
		return { body, warnings }
	}

	/**
	 * Reproduz um ponto de vista no visualizador.
	 *
	 * @param vp ponto de vista (formato BCF-API 3.0)
	 * @param animate suaviza o movimento da câmera
	 */
	async apply(vp: BcfViewpointBody, animate = true): Promise<ApplyResult> {
		const { engine } = this
		const warnings: string[] = []
		const base = engine.baseMatrix
		const comps = vp.components ?? {}

		// cortes
		engine.sections.clear()
		let skipped = 0
		for (const plane of vp.clipping_planes ?? []) {
			const world: Plane | null = clippingPlaneFromBcf(plane, base)
			const section = world === null ? null : sectionFromPlane(world)
			if (section === null) {
				skipped++
			} else {
				engine.sections.add(section.axis, section.position, section.flip)
			}
		}
		if (skipped > 0) {
			warnings.push(t('bimcde', '{n} clipping planes were skipped because they are not aligned to an axis.', { n: skipped }))
		}

		// visibilidade
		let missing = 0
		if (comps.visibility) {
			const listed = await fromComponents(engine, comps.visibility.exceptions)
			missing += listed.missing
			if (comps.visibility.default_visibility) {
				await engine.selection.setHidden(listed.items)
			} else {
				await engine.selection.setHidden(await engine.itemsExcept(listed.items))
			}
		} else {
			await engine.selection.showAll()
		}

		// cores
		const groups = []
		for (const group of comps.coloring ?? []) {
			const color = parseBcfColor(group.color)
			if (color === null) {
				continue
			}
			const found = await fromComponents(engine, group.components)
			missing += found.missing
			groups.push({ hex: color.hex, items: new Map([...found.items].map(([m, ids]) => [m, [...ids]])) })
		}
		await engine.coloring.apply(groups)

		// seleção
		const selected = await fromComponents(engine, comps.selection ?? [])
		missing += selected.missing
		await engine.selection.setMany(selected.items)

		if (missing > 0) {
			warnings.push(t('bimcde', '{n} elements of this viewpoint are not in the loaded models.', { n: missing }))
		}

		// câmera por último: ela é o que o usuário vê primeiro
		const camera = cameraFromBcf(vp, base)
		if (camera === null) {
			warnings.push(t('bimcde', 'This viewpoint has no valid camera.'))
		} else {
			await engine.setCameraState(camera, animate)
		}
		return { warnings }
	}
}
