/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Interface das ferramentas do visualizador 3D: barra de ferramentas, painel lateral com abas
 * (propriedades, árvore, modelos, cortes, medições) e o clique no modelo.
 *
 * DOM puro, sem Vue (o bundle do visualizador já carrega three.js e That Open). Os atributos
 * `data-*` do contêiner e dos botões são o gancho dos testes e2e; nada deles é sensível.
 */
import type { IfcEngine } from '../engine/IfcEngine.ts'
import type { ViewPreset } from '../engine/tools/viewPresets.ts'
import type { IssuesPanel } from './IssuesPanel.ts'

import { t } from '@nextcloud/l10n'
import { VIEW_PRESETS } from '../engine/tools/viewPresets.ts'
import { button, h } from './dom.ts'
import { ModelsPanel } from './ModelsPanel.ts'
import { PropertiesPanel } from './PropertiesPanel.ts'
import { MeasurePanel, SectionsPanel } from './ToolsPanels.ts'
import { TreePanel } from './TreePanel.ts'

export interface ViewerUiOptions {
	/** Carrega um modelo (o app cuida do progresso e dos erros). */
	onLoad: (fileId: number) => Promise<void>
	/** Descarrega um modelo. */
	onUnload: (fileId: number) => Promise<void>
	/** Painel de apontamentos (ausente quando o arquivo não pertence a uma obra). */
	issues?: IssuesPanel
}

/** Deslocamento máximo (px) entre apertar e soltar para ainda contar como clique, não arrasto. */
const CLICK_SLOP = 4

/**
 *
 * @param preset vista predefinida
 */
function presetLabel(preset: ViewPreset): string {
	switch (preset) {
		case 'top': return t('bimcde', 'Top')
		case 'bottom': return t('bimcde', 'Bottom')
		case 'front': return t('bimcde', 'Front')
		case 'back': return t('bimcde', 'Back')
		case 'left': return t('bimcde', 'Left')
		case 'right': return t('bimcde', 'Right')
		case 'iso': return t('bimcde', 'Isometric')
	}
}

export class ViewerUi {
	readonly models: ModelsPanel
	private readonly properties = new PropertiesPanel()
	private readonly panels: Record<string, HTMLElement>
	private readonly tabs = new Map<string, HTMLButtonElement>()
	private projection!: HTMLButtonElement

	constructor(private readonly root: HTMLElement, private readonly engine: IfcEngine, options: ViewerUiOptions) {
		this.models = new ModelsPanel({ onLoad: options.onLoad, onUnload: options.onUnload })
		const tree = new TreePanel(engine)
		const sections = new SectionsPanel(engine)
		const measure = new MeasurePanel(engine)
		this.panels = {
			properties: this.properties.el,
			tree: tree.el,
			models: this.models.el,
			sections: sections.el,
			measure: measure.el,
			...(options.issues ? { issues: options.issues.el } : {}),
		}

		const side = h('aside', { class: 'bimcde-panel', attrs: { 'aria-label': t('bimcde', 'Viewer panels') } })
		const tablist = h('div', { class: 'bimcde-tabs', attrs: { role: 'tablist' } })
		const titles: Array<[string, string]> = [
			['properties', t('bimcde', 'Properties')],
			['tree', t('bimcde', 'Tree')],
			['models', t('bimcde', 'Models')],
			['sections', t('bimcde', 'Sections')],
			['measure', t('bimcde', 'Measurements')],
			...(options.issues ? [['issues', t('bimcde', 'Issues')] as [string, string]] : []),
		]
		for (const [key, title] of titles) {
			const tab = h('button', { class: 'bimcde-tab', text: title, attrs: { type: 'button', role: 'tab', 'data-tab': key }, on: { click: () => this.select(key) } })
			this.tabs.set(key, tab)
			tablist.append(tab)
		}
		side.append(tablist, ...Object.values(this.panels))
		root.append(this.toolbar(), side)
		this.select('models')

		engine.selection.onChange.on(() => void this.onSelection())
		engine.onModels.on((ids) => {
			this.models.setLoaded(ids)
			root.dataset.models = String(ids.length)
		})
		engine.sections.onChange.on(() => {
			root.dataset.clipPlanes = String(engine.sections.count)
		})
		engine.measure.onChange.on((list) => {
			root.dataset.measurements = String(list.length)
		})
		engine.measure.onState.on(() => {
			root.dataset.measureMode = engine.measure.mode ?? ''
			root.dataset.measurePending = String(engine.measure.pendingCount)
		})
		root.dataset.clipPlanes = '0'
		root.dataset.measurements = '0'
		root.dataset.selected = '0'
		this.bindPointer()
	}

	/**
	 * Mostra uma aba do painel lateral.
	 *
	 * @param key chave da aba
	 */
	select(key: string): void {
		for (const [name, panel] of Object.entries(this.panels)) {
			panel.hidden = name !== key
		}
		for (const [name, tab] of this.tabs) {
			tab.setAttribute('aria-selected', String(name === key))
			tab.classList.toggle('is-active', name === key)
		}
	}

	private toolbar(): HTMLElement {
		const { engine } = this
		const views = h('select', {
			class: 'bimcde-select',
			attrs: { 'aria-label': t('bimcde', 'Standard views'), 'data-tool': 'view' },
			on: { change: (e) => {
				const select = e.target as HTMLSelectElement
				if (select.value !== '') {
					void engine.setView(select.value as ViewPreset)
				}
				select.value = ''
			} },
		}, h('option', { text: t('bimcde', 'Views'), attrs: { value: '' } }), ...VIEW_PRESETS.map((p) => h('option', { text: presetLabel(p), attrs: { value: p } })))

		this.projection = button(this.projectionLabel(), () => {
			void engine.toggleProjection().then(() => {
				this.projection.textContent = this.projectionLabel()
				this.root.dataset.projection = engine.projection
			})
		}, 'projection')
		this.root.dataset.projection = engine.projection

		const measureButton = (mode: 'distance' | 'area', label: string): HTMLButtonElement => {
			const b = button(label, () => {
				engine.measure.setMode(engine.measure.mode === mode ? null : mode)
				this.select('measure')
			}, 'measure-' + mode)
			b.setAttribute('aria-pressed', 'false')
			engine.measure.onState.on(() => b.setAttribute('aria-pressed', String(engine.measure.mode === mode)))
			return b
		}

		return h(
			'div',
			{ class: 'bimcde-toolbar', attrs: { role: 'toolbar', 'aria-label': t('bimcde', 'Viewer tools') } },
			button(t('bimcde', 'Fit to view'), () => void engine.fitAll(), 'fit'),
			views,
			this.projection,
			h('span', { class: 'bimcde-toolbar__sep' }),
			button(t('bimcde', 'Hide'), () => void engine.selection.hideSelected(), 'hide'),
			button(t('bimcde', 'Isolate'), () => void engine.selection.isolateSelected(), 'isolate'),
			button(t('bimcde', 'Show all'), () => void engine.selection.showAll(), 'show-all'),
			h('span', { class: 'bimcde-toolbar__sep' }),
			measureButton('distance', t('bimcde', 'Distance')),
			measureButton('area', t('bimcde', 'Area')),
			button(t('bimcde', 'Volume'), () => {
				this.select('measure')
				void engine.measure.measureVolume(engine.selection.selected)
			}, 'measure-volume'),
		)
	}

	private projectionLabel(): string {
		return this.engine.projection === 'Perspective' ? t('bimcde', 'Perspective') : t('bimcde', 'Orthographic')
	}

	/** Atualiza o painel de propriedades e os atributos de teste quando a seleção muda. */
	private async onSelection(): Promise<void> {
		const { selection } = this.engine
		this.root.dataset.selected = String(selection.count)
		let last: { modelId: string, localId: number } | null = null
		for (const [modelId, ids] of selection.selected) {
			for (const localId of ids) {
				last = { modelId, localId }
			}
		}
		if (last === null) {
			delete this.root.dataset.selectedGuid
			this.properties.show(null, 0)
			return
		}
		const props = await this.engine.getProperties(last.modelId, last.localId)
		// a seleção pode ter mudado enquanto as propriedades eram lidas
		if (selection.count === 0) {
			return
		}
		this.root.dataset.selectedGuid = props?.guid ?? ''
		this.properties.show(props, selection.count)
	}

	/** Clique (sem arrasto) seleciona ou, com uma medição ativa, marca um ponto. */
	private bindPointer(): void {
		const canvas = this.engine.context.canvas()
		let down: { x: number, y: number } | null = null
		canvas.addEventListener('pointerdown', (e) => {
			down = { x: e.clientX, y: e.clientY }
		})
		canvas.addEventListener('pointerup', (e) => {
			if (down === null || Math.hypot(e.clientX - down.x, e.clientY - down.y) > CLICK_SLOP) {
				down = null
				return
			}
			down = null
			void this.click(e)
		})
	}

	private async click(e: PointerEvent): Promise<void> {
		const { selection, measure } = this.engine
		if (measure.mode !== null) {
			const hit = await selection.raycast(e.clientX, e.clientY)
			if (hit) {
				measure.addPoint(hit.point)
			}
			return
		}
		await selection.pick(e.clientX, e.clientY, e.ctrlKey || e.metaKey || e.shiftKey)
		// quem clica no modelo quer ver as propriedades; quem seleciona pela árvore continua nela
		this.select('properties')
	}
}
