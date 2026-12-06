/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Painel de propriedades do item selecionado: nome, categoria, GlobalId, atributos e Psets.
 */
import type { ElementProperties } from '../engine/tools/properties.ts'

import { t } from '@nextcloud/l10n'
import { clear, h } from './dom.ts'

export class PropertiesPanel {
	readonly el = h('div', { class: 'bimcde-panel__body', attrs: { 'data-panel': 'properties' } })

	constructor() {
		this.show(null, 0)
	}

	/**
	 * Mostra as propriedades de um item.
	 *
	 * @param props propriedades do item em foco (null = nada selecionado)
	 * @param count quantos itens estão selecionados no total
	 */
	show(props: ElementProperties | null, count: number): void {
		clear(this.el)
		if (props === null) {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', 'Click an element in the model to see its properties.') }))
			return
		}
		this.el.append(h('h3', { class: 'bimcde-panel__title', text: props.name ?? props.category, attrs: { 'data-field': 'name' } }))
		if (count > 1) {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', '{count} elements selected. Showing the last one.', { count }) }))
		}
		this.el.append(this.table(t('bimcde', 'Identification'), [
			{ name: t('bimcde', 'Category'), value: props.category },
			{ name: 'GlobalId', value: props.guid ?? '—', field: 'guid' },
		]))
		if (props.attributes.length > 0) {
			this.el.append(this.table(t('bimcde', 'Attributes'), props.attributes))
		}
		if (props.psets.length === 0) {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', 'This element has no property sets.') }))
		}
		for (const set of props.psets) {
			this.el.append(this.table(set.name, set.rows))
		}
	}

	private table(title: string, rows: Array<{ name: string, value: string, field?: string }>): HTMLElement {
		const body = h('tbody')
		for (const row of rows) {
			body.append(h(
				'tr',
				{},
				h('th', { text: row.name, attrs: { scope: 'row' } }),
				h('td', { text: row.value, attrs: row.field ? { 'data-field': row.field } : {} }),
			))
		}
		return h(
			'details',
			{ class: 'bimcde-pset', attrs: { open: '' } },
			h('summary', { text: title }),
			h('table', { class: 'bimcde-props' }, body),
		)
	}
}
