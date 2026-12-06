/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cortes (planos de seção) do visualizador. Cada corte é um plano alinhado a um eixo do mundo
 * (X, Y vertical ou Z — o mundo do three é Y-up, o IFC é Z-up) com posição e lado mantido.
 *
 * O array `planes` é entregue por referência ao renderizador e aos modelos; por isso é alterado
 * sempre no mesmo lugar (`splice`), nunca substituído.
 */
import type { EngineContext } from './context.ts'

import { Plane, Vector3 } from 'three'
import { Emitter } from './context.ts'

export type SectionAxis = 'x' | 'y' | 'z'

export interface Section {
	id: number
	axis: SectionAxis
	/** Coordenada do plano no eixo, em unidades do mundo (metros). */
	position: number
	/** Falso mantém o lado de coordenadas menores; verdadeiro mantém o lado maior. */
	flip: boolean
	plane: Plane
}

const UNIT: Record<SectionAxis, Vector3> = {
	x: new Vector3(1, 0, 0),
	y: new Vector3(0, 1, 0),
	z: new Vector3(0, 0, 1),
}

/**
 * Plano que mantém um dos lados da posição no eixo.
 *
 * @param plane plano a ajustar (alterado no lugar)
 * @param axis eixo do mundo
 * @param position coordenada do corte
 * @param flip lado mantido
 */
export function setPlane(plane: Plane, axis: SectionAxis, position: number, flip: boolean): void {
	// distância assinada ≥ 0 é o lado mantido (convenção do three.js)
	if (flip) {
		plane.normal.copy(UNIT[axis])
		plane.constant = -position
	} else {
		plane.normal.copy(UNIT[axis]).negate()
		plane.constant = position
	}
}

/**
 * Plano qualquer → corte alinhado a um eixo, se o plano for (quase) perpendicular a um deles.
 * Os cortes do visualizador são alinhados aos eixos; pontos de vista de outras ferramentas podem
 * trazer planos inclinados, que não têm como ser representados aqui.
 *
 * @param plane plano do three (lado mantido = distância assinada ≥ 0)
 * @return eixo, posição e lado mantido, ou null se o plano é inclinado
 */
export function sectionFromPlane(plane: Plane): { axis: SectionAxis, position: number, flip: boolean } | null {
	const n = plane.normal
	for (const axis of ['x', 'y', 'z'] as const) {
		const component = n[axis]
		if (Math.abs(Math.abs(component) - 1) < 1e-4) {
			const flip = component > 0
			// com flip: n = +eixo e constant = -posição; sem flip: n = -eixo e constant = posição
			return { axis, position: flip ? -plane.constant : plane.constant, flip }
		}
	}
	return null
}

export class Sections {
	/** Planos ativos; mesma referência passada ao renderizador e aos modelos. */
	readonly planes: Plane[] = []
	readonly items: Section[] = []
	readonly onChange = new Emitter<Section[]>()
	private nextId = 1

	constructor(private readonly ctx: EngineContext) {
		ctx.renderer().clippingPlanes = this.planes
	}

	/** Quantidade de cortes ativos. */
	get count(): number {
		return this.items.length
	}

	/**
	 * Cria um corte.
	 *
	 * @param axis eixo do corte
	 * @param position coordenada inicial no eixo
	 * @param flip lado mantido (veja `Section.flip`)
	 * @return o corte criado
	 */
	add(axis: SectionAxis, position: number, flip = false): Section {
		const section: Section = { id: this.nextId++, axis, position, flip, plane: new Plane() }
		setPlane(section.plane, axis, position, flip)
		this.items.push(section)
		this.planes.push(section.plane)
		this.apply()
		return section
	}

	/**
	 * Move ou inverte um corte.
	 *
	 * @param id id do corte
	 * @param changes novos valores (os omitidos ficam como estão)
	 * @param changes.position nova posição do corte
	 * @param changes.flip novo lado mantido
	 */
	update(id: number, changes: { position?: number, flip?: boolean }): void {
		const section = this.items.find((s) => s.id === id)
		if (!section) {
			return
		}
		section.position = changes.position ?? section.position
		section.flip = changes.flip ?? section.flip
		setPlane(section.plane, section.axis, section.position, section.flip)
		this.apply()
	}

	/**
	 * Remove um corte.
	 *
	 * @param id id do corte
	 */
	remove(id: number): void {
		const index = this.items.findIndex((s) => s.id === id)
		if (index < 0) {
			return
		}
		this.items.splice(index, 1)
		this.planes.splice(index, 1)
		this.apply()
	}

	/** Remove todos os cortes. */
	clear(): void {
		this.items.length = 0
		this.planes.length = 0
		this.apply()
	}

	/**
	 * Liga os planos a um modelo recém-carregado.
	 *
	 * @param model modelo do fragments
	 * @param model.useClippingPlanes recebe a lista de planos (por referência)
	 */
	attach(model: { useClippingPlanes(planes: Plane[]): void }): void {
		model.useClippingPlanes(this.planes)
	}

	private apply(): void {
		for (const model of this.ctx.models().values()) {
			this.attach(model)
		}
		this.ctx.refresh()
		this.onChange.emit(this.items)
	}
}
