/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cores atribuídas a itens (usadas pelos pontos de vista: a BCF permite pintar grupos de
 * componentes). Guarda o que foi pintado para poder desfazer.
 */
import type { EngineContext } from './context.ts'

import { Color } from 'three'

export interface ColorGroup {
	/** Cor CSS `#rrggbb`. */
	hex: string
	/** Itens pintados, por modelo. */
	items: Map<string, number[]>
}

export class Coloring {
	/** Itens pintados por modelo (para `clear`). */
	private readonly painted = new Map<string, Set<number>>()

	constructor(private readonly ctx: EngineContext) {}

	/** Grupos atuais (cor → itens), na forma usada para gravar um ponto de vista. */
	get groups(): ColorGroup[] {
		return this.current
	}

	private current: ColorGroup[] = []

	/**
	 * Pinta os grupos (substitui o que estava pintado).
	 *
	 * @param groups grupos de itens e a cor de cada um
	 */
	async apply(groups: ColorGroup[]): Promise<void> {
		await this.clear()
		for (const group of groups) {
			for (const [modelId, ids] of group.items) {
				const model = this.ctx.models().get(modelId)
				if (!model || ids.length === 0) {
					continue
				}
				await model.setColor(ids, new Color(group.hex))
				const set = this.painted.get(modelId) ?? new Set<number>()
				ids.forEach((id) => set.add(id))
				this.painted.set(modelId, set)
			}
		}
		this.current = groups
		this.ctx.refresh()
	}

	/** Remove todas as cores atribuídas. */
	async clear(): Promise<void> {
		for (const [modelId, ids] of this.painted) {
			await this.ctx.models().get(modelId)?.resetColor([...ids])
		}
		this.painted.clear()
		this.current = []
		this.ctx.refresh()
	}

	/**
	 * Esquece o que foi pintado num modelo descarregado.
	 *
	 * @param modelId modelo que saiu da cena
	 */
	forget(modelId: string): void {
		this.painted.delete(modelId)
		this.current = this.current
			.map((g) => ({ ...g, items: new Map([...g.items].filter(([id]) => id !== modelId)) }))
			.filter((g) => g.items.size > 0)
	}
}
