/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Medições: distância entre dois pontos, área de um polígono e volume dos itens selecionados.
 * Os pontos vêm do raio da seleção (`Selection.raycast`); aqui só se guarda o estado e se
 * desenham os marcadores e linhas por cima da cena.
 */
import type { EngineContext, ItemMap } from './context.ts'
import type { Point3 } from './measureMath.ts'

import { BufferGeometry, Group, Line, LineBasicMaterial, Mesh, MeshBasicMaterial, SphereGeometry, Vector3 } from 'three'
import { Emitter } from './context.ts'
import { distance, pathLength, polygonArea } from './measureMath.ts'

export type MeasureMode = 'distance' | 'area' | null

export interface Measurement {
	id: number
	kind: 'distance' | 'area' | 'volume'
	/** Metros, metros quadrados ou metros cúbicos (unidade do modelo convertida pelo web-ifc). */
	value: number
	points: Point3[]
}

const COLOR = '#e63946'

export class Measure {
	readonly results: Measurement[] = []
	readonly onChange = new Emitter<Measurement[]>()
	/** Emite quando o modo ou os pontos pendentes mudam (a interface mostra a dica). */
	readonly onState = new Emitter<void>()
	private modeValue: MeasureMode = null
	private pending: Vector3[] = []
	private nextId = 1
	private readonly overlay = new Group()
	private pendingGroup: Group | null = null

	constructor(private readonly ctx: EngineContext, private readonly scale: () => number) {
		this.overlay.name = 'bimcde-measurements'
		ctx.scene().add(this.overlay)
	}

	get mode(): MeasureMode {
		return this.modeValue
	}

	/** Quantidade de pontos já marcados na medição em andamento. */
	get pendingCount(): number {
		return this.pending.length
	}

	/**
	 * Escolhe a ferramenta (ou desliga com `null`). Descarta a medição em andamento.
	 *
	 * @param mode ferramenta desejada
	 */
	setMode(mode: MeasureMode): void {
		this.modeValue = mode
		this.resetPending()
		this.onState.emit()
	}

	/**
	 * Marca um ponto. A distância termina no segundo; a área, em `finish()`.
	 *
	 * @param point ponto 3D atingido pelo raio
	 */
	addPoint(point: Vector3): void {
		if (this.modeValue === null) {
			return
		}
		this.pending.push(point.clone())
		this.drawPending()
		if (this.modeValue === 'distance' && this.pending.length === 2) {
			this.finish()
			return
		}
		this.onState.emit()
	}

	/** Conclui a medição em andamento (área precisa de 3 pontos ou mais). */
	finish(): void {
		const points = this.pending.map((p) => ({ x: p.x, y: p.y, z: p.z }))
		if (this.modeValue === 'distance' && points.length === 2) {
			this.push('distance', distance(points[0], points[1]), points)
		} else if (this.modeValue === 'area' && points.length >= 3) {
			this.push('area', polygonArea(points), points)
		} else {
			return
		}
		this.resetPending()
		this.onState.emit()
	}

	/**
	 * Volume dos itens selecionados, se o modelo trouxer geometria para isso.
	 *
	 * @param selected itens selecionados por modelo
	 * @return a medição criada, ou null se não há seleção
	 */
	async measureVolume(selected: ItemMap): Promise<Measurement | null> {
		let total = 0
		let any = false
		for (const [modelId, ids] of selected) {
			const model = this.ctx.models().get(modelId)
			if (model && ids.size > 0) {
				total += await model.getItemsVolume([...ids])
				any = true
			}
		}
		return any ? this.push('volume', total, []) : null
	}

	/**
	 * Remove uma medição.
	 *
	 * @param id id da medição
	 */
	remove(id: number): void {
		const index = this.results.findIndex((m) => m.id === id)
		if (index < 0) {
			return
		}
		this.results.splice(index, 1)
		this.redraw()
		this.onChange.emit(this.results)
	}

	/** Apaga todas as medições e a que está em andamento. */
	clear(): void {
		this.results.length = 0
		this.resetPending()
		this.redraw()
		this.onChange.emit(this.results)
		this.onState.emit()
	}

	/** Comprimento da poligonal em andamento (mostrado enquanto se marca a área). */
	get pendingLength(): number {
		return pathLength(this.pending)
	}

	private push(kind: Measurement['kind'], value: number, points: Point3[]): Measurement {
		const result: Measurement = { id: this.nextId++, kind, value, points }
		this.results.push(result)
		this.redraw()
		this.onChange.emit(this.results)
		return result
	}

	private resetPending(): void {
		this.pending = []
		this.redraw()
	}

	private redraw(): void {
		this.overlay.clear()
		this.pendingGroup = null
		for (const m of this.results) {
			if (m.points.length > 0) {
				this.overlay.add(this.draw(m.points.map((p) => new Vector3(p.x, p.y, p.z)), m.kind === 'area'))
			}
		}
		if (this.pending.length > 0) {
			this.drawPending()
		}
	}

	private drawPending(): void {
		if (this.pendingGroup) {
			this.overlay.remove(this.pendingGroup)
		}
		this.pendingGroup = this.draw(this.pending, false)
		this.overlay.add(this.pendingGroup)
	}

	private draw(points: Vector3[], close: boolean): Group {
		const group = new Group()
		const radius = this.scale() * 0.004
		const markerMaterial = new MeshBasicMaterial({ color: COLOR, depthTest: false })
		for (const p of points) {
			const marker = new Mesh(new SphereGeometry(radius, 12, 12), markerMaterial)
			marker.position.copy(p)
			marker.renderOrder = 999
			group.add(marker)
		}
		if (points.length > 1) {
			const line = new Line(new BufferGeometry().setFromPoints(close ? [...points, points[0]] : points), new LineBasicMaterial({ color: COLOR, depthTest: false }))
			line.renderOrder = 999
			group.add(line)
		}
		return group
	}
}
