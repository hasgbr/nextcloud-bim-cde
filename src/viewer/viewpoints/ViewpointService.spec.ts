/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { IfcEngine } from '../engine/IfcEngine.ts'
import type { ItemMap } from '../engine/tools/context.ts'
import type { WorldCamera } from './bcfSpace.ts'

import { Matrix4, Plane, Vector3 } from 'three'
import { describe, expect, it, vi } from 'vitest'
import { setPlane } from '../engine/tools/Sections.ts'
import { ViewpointService } from './ViewpointService.ts'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string, vars?: Record<string, unknown>) => text.replace(/\{(\w+)\}/g, (_m, k: string) => String(vars?.[k])) }))

const GUIDS = ['0aaaaaaaaaaaaaaaaaaaa0', '1bbbbbbbbbbbbbbbbbbbb1', '2cccccccccccccccccccc2', '3dddddddddddddddddddd3']

/** Motor falso: um modelo "7" com 4 itens (ids locais 10..13), cada um com seu GUID. */
function fakeEngine(over: { hidden?: number[], selected?: number[], base?: Matrix4, camera?: WorldCamera } = {}) {
	const guidOf = (id: number): string | null => GUIDS[id - 10] ?? null
	const camera: WorldCamera = over.camera ?? { position: new Vector3(5, 4, 3), direction: new Vector3(0, 0, -1), up: new Vector3(0, 1, 0), projection: 'perspective', fov: 60, viewHeight: 0 }
	const planes: Plane[] = []
	const sectionAdds: Array<[string, number, boolean]> = []
	const calls = { hidden: null as ItemMap | null, selected: null as ItemMap | null, camera: null as WorldCamera | null, colors: [] as unknown[] }
	const engine = {
		baseMatrix: over.base ?? new Matrix4(),
		cameraState: () => camera,
		setCameraState: async (c: WorldCamera) => { calls.camera = c },
		snapshot: () => 'SNAP',
		sections: {
			planes,
			clear: () => planes.splice(0),
			add: (axis: string, position: number, flip: boolean) => { sectionAdds.push([axis, position, flip]) },
		},
		selection: {
			selected: new Map(over.selected ? [['7', new Set(over.selected)]] : []) as ItemMap,
			hidden: new Map(over.hidden ? [['7', new Set(over.hidden)]] : []) as ItemMap,
			showAll: async () => { calls.hidden = new Map() },
			setHidden: async (m: ItemMap) => { calls.hidden = m },
			setMany: async (m: ItemMap) => { calls.selected = m },
		},
		coloring: { groups: [] as unknown[], apply: async (g: unknown[]) => { calls.colors = g } },
		readyModelIds: ['7'],
		guidsOf: async (_m: string, ids: number[]) => ids.map(guidOf),
		localIdsOf: async (_m: string, guids: string[]) => guids.map((g) => (GUIDS.includes(g) ? GUIDS.indexOf(g) + 10 : null)),
		totalItemsWithGeometry: async () => 4,
		visibleItems: async () => new Map([['7', new Set([10, 11, 12, 13].filter((i) => !(over.hidden ?? []).includes(i)))]]) as ItemMap,
		itemsExcept: async (keep: ItemMap) => new Map([['7', new Set([10, 11, 12, 13].filter((i) => !keep.get('7')?.has(i)))]]) as ItemMap,
	}
	return { engine: engine as unknown as IfcEngine, calls, planes, sectionAdds }
}

describe('ViewpointService.capture', () => {
	it('grava câmera, seleção por IfcGuid e imagem', async () => {
		const { engine } = fakeEngine({ selected: [11] })
		const { body, warnings } = await new ViewpointService(engine).capture()
		expect(warnings).toEqual([])
		expect(body.perspective_camera?.field_of_view).toBe(60)
		expect(body.components?.selection).toEqual([{ ifc_guid: GUIDS[1] }])
		expect(body.snapshot).toEqual({ snapshot_type: 'png', snapshot_data: 'SNAP' })
		expect(body.components?.visibility).toBeUndefined()
	})

	it('sem imagem quando não pedida', async () => {
		const { body } = await new ViewpointService(fakeEngine().engine).capture(false)
		expect(body.snapshot).toBeUndefined()
	})

	it('poucos ocultos: padrão visível e os ocultos como exceção', async () => {
		const { body } = await new ViewpointService(fakeEngine({ hidden: [12] }).engine).capture(false)
		expect(body.components?.visibility).toEqual({ default_visibility: true, exceptions: [{ ifc_guid: GUIDS[2] }], view_setup_hints: {} })
	})

	it('maioria oculta: padrão oculto e os visíveis como exceção', async () => {
		const { body } = await new ViewpointService(fakeEngine({ hidden: [10, 11, 12] }).engine).capture(false)
		expect(body.components?.visibility).toEqual({ default_visibility: false, exceptions: [{ ifc_guid: GUIDS[3] }], view_setup_hints: {} })
	})

	it('cortes saem como planos da BCF (Z para cima)', async () => {
		const { engine, planes } = fakeEngine()
		const plane = new Plane()
		setPlane(plane, 'y', 6.5, false)
		planes.push(plane)
		const { body } = await new ViewpointService(engine).capture(false)
		expect(body.clipping_planes).toHaveLength(1)
		expect(body.clipping_planes![0].location.z).toBeCloseTo(6.5, 9)
		// mantém o que está abaixo: a BCF aponta para o lado removido (para cima)
		expect(body.clipping_planes![0].direction.z).toBeCloseTo(1, 9)
	})
})

describe('orçamento de componentes', () => {
	it('muita visibilidade: descarta a visibilidade e avisa, mantém a seleção', async () => {
		const { engine } = fakeEngine({ selected: [11], hidden: [12] })
		// 13000 ocultos sintéticos
		const many = new Set<number>(Array.from({ length: 13000 }, (_v, i) => i + 100))
		;(engine as unknown as { selection: { hidden: ItemMap } }).selection.hidden = new Map([['7', many]])
		;(engine as unknown as { totalItemsWithGeometry: () => Promise<number> }).totalItemsWithGeometry = async () => 100000
		;(engine as unknown as { guidsOf: (m: string, ids: number[]) => Promise<string[]> }).guidsOf = async (_m, ids) => ids.map((i) => (i === 11 ? GUIDS[1] : 'A'.repeat(21) + String(i % 10)))
		const { body, warnings } = await new ViewpointService(engine).capture(false)
		expect(body.components?.visibility).toBeUndefined()
		expect(body.components?.selection).toHaveLength(1)
		expect(warnings).toContain('Too many hidden elements: the visibility was not saved in this viewpoint.')
	})
})

describe('ViewpointService.apply', () => {
	it('reproduz seleção e visibilidade e avisa dos GUIDs que não existem', async () => {
		const { engine, calls } = fakeEngine()
		const unknown = '9zzzzzzzzzzzzzzzzzzzz9'
		const result = await new ViewpointService(engine).apply({
			perspective_camera: { camera_view_point: { x: 1, y: 2, z: 3 }, camera_direction: { x: 0, y: 1, z: 0 }, camera_up_vector: { x: 0, y: 0, z: 1 }, field_of_view: 50 },
			components: {
				selection: [{ ifc_guid: GUIDS[0] }, { ifc_guid: unknown }],
				visibility: { default_visibility: false, exceptions: [{ ifc_guid: GUIDS[0] }, { ifc_guid: GUIDS[1] }], view_setup_hints: {} },
			},
		}, false)
		expect([...calls.selected!.get('7')!]).toEqual([10])
		// padrão oculto: ocultos são todos menos as exceções
		expect([...calls.hidden!.get('7')!].sort()).toEqual([12, 13])
		expect(result.warnings.some((w) => w.includes('1 elements'))).toBe(true)
		expect(calls.camera?.fov).toBe(50)
		// posição BCF (1,2,3) é (1,3,-2) no mundo
		expect(calls.camera!.position.toArray()).toEqual([1, 3, -2])
	})

	it('padrão visível: só as exceções ficam ocultas', async () => {
		const { engine, calls } = fakeEngine()
		await new ViewpointService(engine).apply({
			perspective_camera: { camera_view_point: { x: 0, y: 0, z: 0 }, camera_direction: { x: 1, y: 0, z: 0 }, camera_up_vector: { x: 0, y: 0, z: 1 }, field_of_view: 60 },
			components: { visibility: { default_visibility: true, exceptions: [{ ifc_guid: GUIDS[3] }], view_setup_hints: {} } },
		}, false)
		expect([...calls.hidden!.get('7')!]).toEqual([13])
	})

	it('corte alinhado entra; inclinado é ignorado com aviso', async () => {
		const { engine, sectionAdds } = fakeEngine()
		const result = await new ViewpointService(engine).apply({
			perspective_camera: { camera_view_point: { x: 0, y: 0, z: 0 }, camera_direction: { x: 1, y: 0, z: 0 }, camera_up_vector: { x: 0, y: 0, z: 1 }, field_of_view: 60 },
			clipping_planes: [
				{ location: { x: 0, y: 0, z: 4 }, direction: { x: 0, y: 0, z: 1 } },
				{ location: { x: 0, y: 0, z: 0 }, direction: { x: 1, y: 1, z: 0 } },
			],
		}, false)
		expect(sectionAdds).toEqual([['y', 4, false]])
		expect(result.warnings.some((w) => w.startsWith('1 clipping planes'))).toBe(true)
	})

	it('sem câmera válida avisa e não mexe na câmera', async () => {
		const { engine, calls } = fakeEngine()
		const result = await new ViewpointService(engine).apply({}, false)
		expect(calls.camera).toBeNull()
		expect(result.warnings).toContain('This viewpoint has no valid camera.')
	})

	it('cores inválidas são ignoradas', async () => {
		const { engine, calls } = fakeEngine()
		await new ViewpointService(engine).apply({
			perspective_camera: { camera_view_point: { x: 0, y: 0, z: 0 }, camera_direction: { x: 1, y: 0, z: 0 }, camera_up_vector: { x: 0, y: 0, z: 1 }, field_of_view: 60 },
			components: { coloring: [{ color: 'nao-e-cor', components: [{ ifc_guid: GUIDS[0] }] }, { color: 'FF0000', components: [{ ifc_guid: GUIDS[1] }] }] },
		}, false)
		expect(calls.colors).toHaveLength(1)
		expect((calls.colors[0] as { hex: string }).hex).toBe('#ff0000')
	})
})
