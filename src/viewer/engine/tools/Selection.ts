/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { Vector3 } from 'three'
/**
 * Seleção por clique, destaque e visibilidade (ocultar, isolar, mostrar tudo) dos itens.
 */
import type { EngineContext, ItemMap } from './context.ts'

import { RenderedFaces } from '@thatopen/fragments'
import { Color, Vector2 } from 'three'
import { Emitter } from './context.ts'

/** Cor do destaque da seleção. */
const HIGHLIGHT = { color: new Color('#ffb703'), renderedFaces: RenderedFaces.TWO, opacity: 1, transparent: false }

export class Selection {
	/** Itens selecionados, por modelo. */
	readonly selected: ItemMap = new Map()
	/** Emite a seleção atual sempre que muda. */
	readonly onChange = new Emitter<ItemMap>()
	/** Itens (com geometria) ocultos, por modelo; a árvore usa isto para desenhar os olhos. */
	readonly hidden: ItemMap = new Map()
	/** Emite quando a visibilidade de itens muda (a árvore atualiza os olhos). */
	readonly onVisibility = new Emitter<void>()

	constructor(private readonly ctx: EngineContext) {}

	/** Quantidade total de itens selecionados. */
	get count(): number {
		let total = 0
		for (const ids of this.selected.values()) {
			total += ids.size
		}
		return total
	}

	/**
	 * Seleciona o item sob o ponto da tela.
	 *
	 * @param clientX posição X do ponteiro (coordenadas da janela)
	 * @param clientY posição Y do ponteiro
	 * @param additive soma ao que já está selecionado (Ctrl/Shift) em vez de trocar
	 * @return o item atingido, ou null se o clique foi no vazio
	 */
	async pick(clientX: number, clientY: number, additive: boolean): Promise<{ modelId: string, localId: number } | null> {
		const hit = await this.raycast(clientX, clientY)
		if (!additive) {
			await this.clear(false)
		}
		if (hit === null) {
			this.onChange.emit(this.selected)
			return null
		}
		await this.toggle(hit.modelId, hit.localId, additive)
		return hit
	}

	/**
	 * Raio da câmera até o primeiro item.
	 *
	 * @param clientX posição X do ponteiro
	 * @param clientY posição Y do ponteiro
	 * @return o item e o ponto 3D atingidos, ou null
	 */
	async raycast(clientX: number, clientY: number): Promise<{ modelId: string, localId: number, point: Vector3 } | null> {
		const mouse = new Vector2(clientX, clientY)
		let best: { modelId: string, localId: number, point: Vector3, distance: number } | null = null
		for (const [modelId, model] of this.ctx.models()) {
			const result = await model.raycast({ camera: this.ctx.camera(), mouse, dom: this.ctx.canvas() })
			if (result && (best === null || result.distance < best.distance)) {
				best = { modelId, localId: result.localId, point: result.point, distance: result.distance }
			}
		}
		return best === null ? null : { modelId: best.modelId, localId: best.localId, point: best.point }
	}

	/**
	 * Marca ou desmarca um item.
	 *
	 * @param modelId modelo do item
	 * @param localId id local do item
	 * @param additive se falso, só este item fica selecionado
	 */
	async toggle(modelId: string, localId: number, additive = true): Promise<void> {
		const model = this.ctx.models().get(modelId)
		if (!model) {
			return
		}
		if (!additive) {
			await this.clear(false)
		}
		const ids = this.selected.get(modelId) ?? new Set<number>()
		if (ids.has(localId)) {
			ids.delete(localId)
			await model.resetHighlight([localId])
		} else {
			ids.add(localId)
			await model.highlight([localId], HIGHLIGHT)
		}
		if (ids.size === 0) {
			this.selected.delete(modelId)
		} else {
			this.selected.set(modelId, ids)
		}
		this.ctx.refresh()
		this.onChange.emit(this.selected)
	}

	/**
	 * Seleciona exatamente estes itens (usado pela árvore espacial).
	 *
	 * @param modelId modelo dos itens
	 * @param localIds itens a selecionar
	 */
	async set(modelId: string, localIds: number[]): Promise<void> {
		await this.clear(false)
		const model = this.ctx.models().get(modelId)
		if (model && localIds.length > 0) {
			await model.highlight(localIds, HIGHLIGHT)
			this.selected.set(modelId, new Set(localIds))
		}
		this.ctx.refresh()
		this.onChange.emit(this.selected)
	}

	/**
	 * Seleciona exatamente estes itens, de vários modelos (usado ao abrir um ponto de vista).
	 *
	 * @param items itens por modelo
	 */
	async setMany(items: ItemMap): Promise<void> {
		await this.clear(false)
		for (const [modelId, ids] of items) {
			const model = this.ctx.models().get(modelId)
			if (model && ids.size > 0) {
				await model.highlight([...ids], HIGHLIGHT)
				this.selected.set(modelId, new Set(ids))
			}
		}
		this.ctx.refresh()
		this.onChange.emit(this.selected)
	}

	/**
	 * Oculta exatamente estes itens e mostra o resto (substitui o estado de visibilidade).
	 *
	 * @param hidden itens ocultos por modelo
	 */
	async setHidden(hidden: ItemMap): Promise<void> {
		await this.showAll()
		for (const [modelId, ids] of hidden) {
			if (ids.size > 0) {
				await this.ctx.models().get(modelId)?.setVisible([...ids], false)
				this.markHidden(modelId, [...ids], true)
			}
		}
		this.ctx.refresh()
		this.onVisibility.emit()
	}

	/**
	 * Limpa a seleção.
	 *
	 * @param notify avisa os ouvintes (falso quando outra operação vai avisar em seguida)
	 */
	async clear(notify = true): Promise<void> {
		for (const [modelId, ids] of this.selected) {
			await this.ctx.models().get(modelId)?.resetHighlight([...ids])
		}
		this.selected.clear()
		this.ctx.refresh()
		if (notify) {
			this.onChange.emit(this.selected)
		}
	}

	/** Oculta os itens selecionados. */
	async hideSelected(): Promise<void> {
		for (const [modelId, ids] of this.selected) {
			await this.ctx.models().get(modelId)?.setVisible([...ids], false)
			this.markHidden(modelId, [...ids], true)
		}
		await this.clear()
		this.ctx.refresh()
		this.onVisibility.emit()
	}

	/** Mostra só os itens selecionados e oculta o resto (de todos os modelos). */
	async isolateSelected(): Promise<void> {
		for (const [modelId, model] of this.ctx.models()) {
			const keep = this.selected.get(modelId) ?? new Set<number>()
			await model.setVisible(undefined, false)
			if (keep.size > 0) {
				await model.setVisible([...keep], true)
			}
			const hidden = new Set(await model.getItemsIdsWithGeometry())
			keep.forEach((id) => hidden.delete(id))
			this.hidden.set(modelId, hidden)
		}
		this.ctx.refresh()
		this.onVisibility.emit()
	}

	/** Torna tudo visível de novo. */
	async showAll(): Promise<void> {
		for (const model of this.ctx.models().values()) {
			await model.resetVisible()
		}
		this.hidden.clear()
		this.ctx.refresh()
		this.onVisibility.emit()
	}

	/**
	 * Mostra ou oculta itens (usado pelos olhos da árvore).
	 *
	 * @param modelId modelo dos itens
	 * @param localIds itens afetados
	 * @param visible novo estado
	 */
	async setVisible(modelId: string, localIds: number[], visible: boolean): Promise<void> {
		await this.ctx.models().get(modelId)?.setVisible(localIds, visible)
		this.markHidden(modelId, localIds, !visible)
		this.ctx.refresh()
		this.onVisibility.emit()
	}

	/**
	 * Esquece o estado de um modelo que saiu da cena (seleção e itens ocultos).
	 *
	 * @param modelId modelo descarregado
	 */
	forget(modelId: string): void {
		this.selected.delete(modelId)
		this.hidden.delete(modelId)
		this.onChange.emit(this.selected)
		this.onVisibility.emit()
	}

	private markHidden(modelId: string, localIds: number[], hidden: boolean): void {
		const set = this.hidden.get(modelId) ?? new Set<number>()
		for (const id of localIds) {
			if (hidden) {
				set.add(id)
			} else {
				set.delete(id)
			}
		}
		this.hidden.set(modelId, set)
	}
}
