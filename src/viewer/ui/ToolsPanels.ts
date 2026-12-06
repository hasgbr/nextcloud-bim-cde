/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Painéis de cortes e de medições.
 */
import type { IfcEngine } from '../engine/IfcEngine.ts'
import type { Measurement } from '../engine/tools/Measure.ts'
import type { Section, SectionAxis } from '../engine/tools/Sections.ts'

import { t } from '@nextcloud/l10n'
import { Vector3 } from 'three'
import { button, clear, h } from './dom.ts'

/**
 * Formata um número com poucas casas, no idioma da página.
 *
 * @param value valor numérico
 */
function number(value: number): string {
	return new Intl.NumberFormat(document.documentElement.lang || undefined, { maximumFractionDigits: 3 }).format(value)
}

/**
 *
 * @param axis eixo do mundo
 */
function axisLabel(axis: SectionAxis): string {
	switch (axis) {
		case 'y': return t('bimcde', 'Horizontal (plan view)')
		case 'x': return t('bimcde', 'Vertical, X axis')
		case 'z': return t('bimcde', 'Vertical, Z axis')
	}
}

export class SectionsPanel {
	readonly el = h('div', { class: 'bimcde-panel__body', attrs: { 'data-panel': 'sections' } })

	constructor(private readonly engine: IfcEngine) {
		engine.sections.onChange.on(() => this.render())
		this.render()
	}

	private add(axis: SectionAxis): void {
		const box = this.engine.bounds
		if (box.isEmpty()) {
			return
		}
		// começa no meio do modelo, para o corte aparecer logo
		this.engine.sections.add(axis, box.getCenter(new Vector3())[axis])
	}

	private render(): void {
		clear(this.el)
		this.el.append(
			h('p', { class: 'bimcde-hint', text: t('bimcde', 'A section hides everything on one side of a plane. Add as many as you need.') }),
			h(
				'div',
				{ class: 'bimcde-actions' },
				button(t('bimcde', 'Horizontal cut'), () => this.add('y'), 'section-add-y'),
				button(t('bimcde', 'Vertical cut (X)'), () => this.add('x'), 'section-add-x'),
				button(t('bimcde', 'Vertical cut (Z)'), () => this.add('z'), 'section-add-z'),
			),
		)
		const list = h('ul', { class: 'bimcde-sections' })
		for (const section of this.engine.sections.items) {
			list.append(this.row(section))
		}
		this.el.append(list)
		if (this.engine.sections.count > 0) {
			this.el.append(button(t('bimcde', 'Remove all sections'), () => this.engine.sections.clear(), 'section-clear'))
		}
	}

	private row(section: Section): HTMLElement {
		const box = this.engine.bounds
		// limites em centímetros: um passo fixo de 1 cm evita valores "quebrados" no controle
		const min = Math.floor(box.min[section.axis] * 100) / 100
		const max = Math.ceil(box.max[section.axis] * 100) / 100
		const slider = h('input', {
			attrs: { type: 'range', min: String(min), max: String(max), step: '0.01', value: String(section.position), 'aria-label': t('bimcde', 'Section position') },
			on: { input: (e) => this.engine.sections.update(section.id, { position: Number((e.target as HTMLInputElement).value) }) },
		})
		const flip = h('input', {
			attrs: { type: 'checkbox' },
			on: { change: (e) => this.engine.sections.update(section.id, { flip: (e.target as HTMLInputElement).checked }) },
		})
		flip.checked = section.flip
		return h(
			'li',
			{ attrs: { 'data-section': String(section.id), 'data-axis': section.axis } },
			h(
				'div',
				{ class: 'bimcde-sections__head' },
				h('strong', { text: axisLabel(section.axis) }),
				button(t('bimcde', 'Remove'), () => this.engine.sections.remove(section.id), 'section-remove'),
			),
			slider,
			h('label', {}, flip, ' ', t('bimcde', 'Keep the other side')),
		)
	}
}

export class MeasurePanel {
	readonly el = h('div', { class: 'bimcde-panel__body', attrs: { 'data-panel': 'measure' } })

	constructor(private readonly engine: IfcEngine) {
		engine.measure.onChange.on(() => this.render())
		engine.measure.onState.on(() => this.render())
		this.render()
	}

	private hint(): string {
		const { mode, pendingCount } = this.engine.measure
		if (mode === 'distance') {
			return pendingCount === 0 ? t('bimcde', 'Click the first point of the distance.') : t('bimcde', 'Click the second point.')
		}
		if (mode === 'area') {
			return pendingCount < 3
				? t('bimcde', 'Click the corners of the area ({count} of at least 3).', { count: pendingCount })
				: t('bimcde', 'Keep clicking corners, or finish the area.')
		}
		return t('bimcde', 'Pick a measuring tool in the toolbar.')
	}

	private render(): void {
		clear(this.el)
		const { measure } = this.engine
		this.el.append(h('p', { class: 'bimcde-hint', text: this.hint(), attrs: { 'data-field': 'measure-hint' } }))
		if (measure.mode === 'area' && measure.pendingCount >= 3) {
			this.el.append(button(t('bimcde', 'Finish area'), () => measure.finish(), 'measure-finish'))
		}
		const list = h('ul', { class: 'bimcde-measures' })
		for (const m of measure.results) {
			list.append(h(
				'li',
				{ attrs: { 'data-kind': m.kind } },
				h('span', { text: `${this.kind(m)}: ${number(m.value)} ${this.unit(m)}`, attrs: { 'data-field': 'measure-value' } }),
				button(t('bimcde', 'Remove'), () => measure.remove(m.id)),
			))
		}
		this.el.append(list)
		if (measure.results.length > 0) {
			this.el.append(button(t('bimcde', 'Clear measurements'), () => measure.clear(), 'measure-clear'))
		}
	}

	private kind(m: Measurement): string {
		return m.kind === 'distance' ? t('bimcde', 'Distance') : m.kind === 'area' ? t('bimcde', 'Area') : t('bimcde', 'Volume')
	}

	private unit(m: Measurement): string {
		return m.kind === 'distance' ? 'm' : m.kind === 'area' ? 'm²' : 'm³'
	}
}
