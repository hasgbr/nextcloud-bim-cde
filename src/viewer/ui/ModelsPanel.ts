/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Seletor de modelos da obra (federação): lista os `.ifc` que o usuário pode ver nas áreas
 * Em andamento, Compartilhado e Publicado e carrega ou descarrega cada um.
 */
import type { ModelFile } from '../../types.ts'

import { t } from '@nextcloud/l10n'
import { api } from '../../services/api.ts'
import { contextAreaLabel } from '../../services/labels.ts'
import { clear, formatSize, h } from './dom.ts'

export interface ModelsPanelOptions {
	/** Carrega o modelo. */
	onLoad: (fileId: number) => Promise<void>
	/** Descarrega o modelo. */
	onUnload: (fileId: number) => Promise<void>
}

export class ModelsPanel {
	readonly el = h('div', { class: 'bimcde-panel__body', attrs: { 'data-panel': 'models' } })
	private files: ModelFile[] = []
	private loaded = new Set<number>()
	private busy = new Set<number>()
	private error = ''

	constructor(private readonly options: ModelsPanelOptions) {
		this.render()
	}

	/**
	 * Busca a lista de modelos da obra.
	 *
	 * @param project código da obra ('' quando o arquivo não pertence a nenhuma)
	 */
	async load(project: string): Promise<void> {
		this.error = ''
		try {
			this.files = project === '' ? [] : await api.models(project)
		} catch (e) {
			this.files = []
			this.error = e instanceof Error ? e.message : String(e)
		}
		this.render()
	}

	/**
	 * Atualiza quais modelos estão carregados.
	 *
	 * @param ids ids dos arquivos em memória
	 */
	setLoaded(ids: number[]): void {
		this.loaded = new Set(ids)
		this.render()
	}

	private render(): void {
		clear(this.el)
		if (this.error !== '') {
			this.el.append(h('p', { class: 'bimcde-hint bimcde-hint--error', text: this.error }))
			return
		}
		// modelos abertos por link que não aparecem na lista (ex.: outra obra) continuam descarregáveis
		const listed = new Set(this.files.map((f) => f.fileId))
		const extra = [...this.loaded].filter((id) => !listed.has(id))
		if (this.files.length === 0 && extra.length === 0) {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', 'There are no IFC models you can open in this project.') }))
			return
		}
		const list = h('ul', { class: 'bimcde-models' })
		for (const file of this.files) {
			list.append(this.row(file.fileId, file.name, `${contextAreaLabel(file.area)}${file.team ? ' · ' + file.team.code : ''} · ${formatSize(file.size)}`, file.path))
		}
		for (const id of extra) {
			list.append(this.row(id, t('bimcde', 'File {id}', { id }), '', ''))
		}
		this.el.append(list)
	}

	private row(fileId: number, name: string, detail: string, path: string): HTMLElement {
		const box = h('input', {
			attrs: { type: 'checkbox', 'data-file-id': String(fileId), 'aria-label': name },
		})
		box.checked = this.loaded.has(fileId)
		box.disabled = this.busy.has(fileId)
		box.addEventListener('change', () => {
			void this.toggle(fileId, box.checked)
		})
		return h(
			'li',
			{ attrs: { 'data-file-id': String(fileId) } },
			h(
				'label',
				{ attrs: { title: path } },
				box,
				h('span', { class: 'bimcde-models__name', text: name }),
				detail === '' ? null : h('span', { class: 'bimcde-models__detail', text: detail }),
			),
		)
	}

	private async toggle(fileId: number, wanted: boolean): Promise<void> {
		this.busy.add(fileId)
		this.render()
		try {
			await (wanted ? this.options.onLoad(fileId) : this.options.onUnload(fileId))
		} finally {
			this.busy.delete(fileId)
			this.render()
		}
	}
}
