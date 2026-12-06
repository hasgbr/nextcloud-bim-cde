/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Árvore espacial dos modelos carregados (Projeto › Terreno › Edifício › Pavimento › elementos),
 * com seleção ao clicar e um "olho" por ramo para mostrar ou ocultar.
 *
 * Os ramos só são desenhados quando expandidos: um pavimento com milhares de elementos não
 * cria milhares de nós de DOM até alguém abri-lo.
 */
import type { IfcEngine } from '../engine/IfcEngine.ts'
import type { TreeNode } from '../engine/tools/tree.ts'

import { t } from '@nextcloud/l10n'
import { clear, h } from './dom.ts'

/** Ramos até esta profundidade já abrem expandidos (projeto, terreno, edifício). */
const AUTO_EXPAND_DEPTH = 3

interface Row {
	modelId: string
	node: TreeNode
	eye: HTMLButtonElement
}

export class TreePanel {
	readonly el = h('div', { class: 'bimcde-panel__body', attrs: { 'data-panel': 'tree' } })
	private readonly trees = new Map<string, TreeNode>()
	private rows: Row[] = []

	constructor(private readonly engine: IfcEngine) {
		engine.onModels.on(() => void this.sync())
		engine.onReady.on(() => void this.sync())
		engine.selection.onVisibility.on(() => this.refreshVisibility())
		this.render()
	}

	/** Carrega as árvores dos modelos novos e descarta as dos que saíram. */
	async sync(): Promise<void> {
		const loaded = new Set(this.engine.loadedIds.map(String))
		for (const id of [...this.trees.keys()]) {
			if (!loaded.has(id)) {
				this.trees.delete(id)
			}
		}
		// só consulta o worker dos modelos prontos: antes disso ele responde "Model not found"
		// (e registra o erro no console), mesmo que a chamada seja capturada aqui
		const ready = new Set(this.engine.readyIds.map(String))
		for (const id of loaded) {
			if (ready.has(id) && !this.trees.has(id)) {
				try {
					const tree = await this.engine.getTree(id)
					if (tree) {
						this.trees.set(id, tree)
					}
				} catch {
					// falha ao ler a árvore: o painel mostra o modelo sem ramos
				}
			}
		}
		this.render()
		this.refreshVisibility()
	}

	private render(): void {
		clear(this.el)
		this.rows = []
		if (this.trees.size === 0) {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', 'No model loaded.') }))
			return
		}
		for (const [modelId, tree] of this.trees) {
			const list = h('ul', { class: 'bimcde-tree', attrs: { role: 'tree', 'data-model': modelId } })
			list.append(this.item(modelId, tree, 0))
			this.el.append(list)
		}
	}

	private item(modelId: string, node: TreeNode, depth: number): HTMLElement {
		const expandable = node.children.length > 0
		const li = h('li', { attrs: { role: 'treeitem', 'aria-expanded': expandable ? 'false' : '' } })
		if (!expandable) {
			li.removeAttribute('aria-expanded')
		}
		const toggle = h('button', {
			class: 'bimcde-tree__toggle',
			text: expandable ? '▸' : '',
			attrs: { type: 'button', 'aria-label': t('bimcde', 'Expand or collapse'), ...(expandable ? {} : { disabled: '', 'aria-hidden': 'true' }) },
		})
		const eye = h('button', {
			class: 'bimcde-tree__eye',
			attrs: { type: 'button', 'aria-label': t('bimcde', 'Show or hide'), 'aria-pressed': 'true', 'data-action': 'toggle-visibility' },
			text: '👁',
			on: { click: () => void this.toggleVisibility(modelId, node) },
		})
		const label = h('button', {
			class: 'bimcde-tree__label',
			text: node.group ? `${node.label} (${node.children.length})` : node.label,
			attrs: { type: 'button', title: node.category, 'data-action': 'select-node' },
			on: { click: () => void this.engine.selection.set(modelId, node.ids) },
		})
		const children = h('ul', { attrs: { role: 'group' } })
		children.hidden = true
		let drawn = false
		const open = (expand: boolean): void => {
			if (expand && !drawn) {
				for (const child of node.children) {
					children.append(this.item(modelId, child, depth + 1))
				}
				drawn = true
				this.refreshVisibility()
			}
			children.hidden = !expand
			toggle.textContent = expand ? '▾' : '▸'
			li.setAttribute('aria-expanded', String(expand))
		}
		toggle.addEventListener('click', () => open(children.hidden === true))
		li.append(h('div', { class: 'bimcde-tree__row' }, toggle, eye, label), children)
		this.rows.push({ modelId, node, eye })
		if (expandable && depth < AUTO_EXPAND_DEPTH) {
			open(true)
		}
		return li
	}

	/**
	 * Estado do olho de um ramo: `all` visível, `none` tudo oculto, `some` misto.
	 *
	 * @param row linha da árvore
	 */
	private stateOf(row: Row): 'all' | 'none' | 'some' {
		const hidden = this.engine.selection.hidden.get(row.modelId)
		const ids = row.node.ids
		if (!hidden || hidden.size === 0 || ids.length === 0) {
			return 'all'
		}
		let count = 0
		for (const id of ids) {
			if (hidden.has(id)) {
				count++
			}
		}
		return count === 0 ? 'all' : count === ids.length ? 'none' : 'some'
	}

	private async toggleVisibility(modelId: string, node: TreeNode): Promise<void> {
		if (node.ids.length === 0) {
			return
		}
		const hidden = this.engine.selection.hidden.get(modelId)
		const allHidden = hidden !== undefined && node.ids.every((id) => hidden.has(id))
		await this.engine.selection.setVisible(modelId, node.ids, allHidden)
	}

	/** Atualiza os olhos já desenhados conforme os itens ocultos da seleção. */
	private refreshVisibility(): void {
		for (const row of this.rows) {
			const state = this.stateOf(row)
			row.eye.classList.toggle('is-hidden', state === 'none')
			row.eye.classList.toggle('is-mixed', state === 'some')
			row.eye.setAttribute('aria-pressed', String(state !== 'none'))
		}
	}
}
