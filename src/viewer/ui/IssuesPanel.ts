/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Painel de apontamentos do visualizador 3D (etapa 3.4): lista os apontamentos da obra, abre os
 * pontos de vista de cada um (câmera, seleção, visibilidade, cores e cortes) e cria apontamentos
 * ou pontos de vista novos a partir do que está na tela.
 *
 * Os textos dos apontamentos (títulos) entram sempre como `textContent`, via `h()`.
 */
import type { IssueViewpoint, Topic } from '../../services/bcf.ts'
import type { TopicInput } from '../../services/bcf.ts'

import { t } from '@nextcloud/l10n'
import { bcf } from '../../services/bcf.ts'
import { statusLabel } from '../../services/issueLabels.ts'
import { clear, h } from './dom.ts'

/** O que muda entre o visualizador 3D e o de PDF: como gravar e como reproduzir um ponto de vista. */
export interface ViewpointAdapter {
	/** Tipo de ponto de vista que este visualizador cria e abre. */
	kind: '3d' | 'pdf'
	/**
	 * Lê o estado atual como corpo do ponto de vista.
	 *
	 * @throws {Error} com a mensagem para o usuário se não há o que gravar
	 */
	capture: () => Promise<{ body: object, warnings: string[] }>
	/** Reproduz um ponto de vista; devolve os avisos. */
	apply: (viewpoint: IssueViewpoint) => Promise<string[]>
	/** Ligações do apontamento novo (modelos abertos, ou o PDF como referência de documento). */
	links: () => Pick<TopicInput, 'files' | 'document_references'>
}

export interface IssuesPanelOptions {
	adapter: ViewpointAdapter
	/** Código da obra ('' enquanto não se sabe ou se o arquivo não pertence a uma obra). */
	project: () => string
	/** Avisa quando um ponto de vista foi aberto (o que sobrou de aviso, se houver). */
	onOpened?: (warnings: string[]) => void
	/** Avisa depois de ler o estado para gravar (a página guarda a câmera em `data-*` para os testes). */
	onCaptured?: () => void
}

export class IssuesPanel {
	readonly el = h('div', { class: 'bimcde-panel__body', attrs: { 'data-panel': 'issues' } })
	private topics: Topic[] = []
	private viewpoints = new Map<string, IssueViewpoint[]>()
	private expanded: string | null = null
	private message = ''
	private error = ''
	private busy = false

	constructor(private readonly options: IssuesPanelOptions) {
		this.render()
	}

	/** Busca de novo os apontamentos da obra. */
	async load(): Promise<void> {
		const code = this.options.project()
		this.error = ''
		if (code === '') {
			this.topics = []
			this.render()
			return
		}
		try {
			this.topics = await bcf.topics(code)
		} catch (e) {
			this.topics = []
			this.error = e instanceof Error ? e.message : String(e)
		}
		this.render()
	}

	/**
	 * Abre um ponto de vista (usado também pelo link vindo da tela de apontamentos).
	 *
	 * @param topicGuid apontamento
	 * @param viewpointGuid ponto de vista (o primeiro 3D do apontamento se omitido)
	 */
	async open(topicGuid: string, viewpointGuid?: string): Promise<void> {
		const code = this.options.project()
		if (code === '') {
			return
		}
		this.expanded = topicGuid
		try {
			const all = await bcf.viewpoints(code, topicGuid)
			this.viewpoints.set(topicGuid, all)
			const kind = this.options.adapter.kind
			const target = all.find((v) => v.guid === viewpointGuid && v.kind === kind) ?? all.find((v) => v.kind === kind)
			if (target === undefined) {
				this.message = kind === 'pdf' ? t('bimcde', 'This issue has no PDF markup.') : t('bimcde', 'This issue has no 3D viewpoint.')
				this.render()
				return
			}
			const warnings = await this.options.adapter.apply(target)
			this.message = warnings.join(' ')
			this.options.onOpened?.(warnings)
		} catch (e) {
			this.message = e instanceof Error ? e.message : String(e)
		}
		this.render()
	}

	/**
	 * Cria um apontamento com o ponto de vista atual.
	 *
	 * @param title título digitado
	 */
	private async create(title: string): Promise<void> {
		const code = this.options.project()
		if (code === '' || title.trim() === '' || this.busy) {
			return
		}
		this.busy = true
		this.message = ''
		try {
			const { body, warnings } = await this.options.adapter.capture()
			this.options.onCaptured?.()
			const topic = await bcf.createTopic(code, { title: title.trim(), ...this.options.adapter.links() })
			await bcf.createViewpoint(code, topic.guid, body)
			this.message = [t('bimcde', 'Issue {id} created.', { id: topic.server_assigned_id }), ...warnings].join(' ')
			this.expanded = topic.guid
			this.topics = [topic, ...this.topics]
			this.viewpoints.delete(topic.guid)
		} catch (e) {
			this.message = e instanceof Error ? e.message : String(e)
		} finally {
			this.busy = false
		}
		this.render()
		await this.expand(this.expanded)
	}

	/**
	 * Acrescenta o ponto de vista atual a um apontamento que já existe.
	 *
	 * @param topic apontamento
	 */
	private async addViewpoint(topic: Topic): Promise<void> {
		const code = this.options.project()
		if (code === '' || this.busy) {
			return
		}
		this.busy = true
		try {
			const { body, warnings } = await this.options.adapter.capture()
			this.options.onCaptured?.()
			await bcf.createViewpoint(code, topic.guid, body)
			this.message = [t('bimcde', 'Viewpoint added to {id}.', { id: topic.server_assigned_id }), ...warnings].join(' ')
			this.viewpoints.delete(topic.guid)
		} catch (e) {
			this.message = e instanceof Error ? e.message : String(e)
		} finally {
			this.busy = false
		}
		this.render()
		await this.expand(topic.guid)
	}

	private async expand(guid: string | null): Promise<void> {
		this.expanded = guid
		const code = this.options.project()
		if (guid !== null && code !== '' && !this.viewpoints.has(guid)) {
			try {
				this.viewpoints.set(guid, await bcf.viewpoints(code, guid))
			} catch {
				this.viewpoints.set(guid, [])
			}
		}
		this.render()
	}

	private render(): void {
		clear(this.el)
		const code = this.options.project()
		if (code === '') {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', 'Issues are available for files that belong to a project.') }))
			return
		}
		const input = h('input', { class: 'bimcde-input', attrs: { type: 'text', maxlength: '255', 'aria-label': t('bimcde', 'Issue title'), placeholder: t('bimcde', 'Issue title'), 'data-field': 'issue-title' } })
		const form = h('form', {
			class: 'bimcde-issue-form',
			on: { submit: (e) => {
				e.preventDefault()
				const title = input.value
				input.value = ''
				void this.create(title)
			} },
		}, input, h('button', { class: 'bimcde-btn', text: this.options.adapter.kind === 'pdf' ? t('bimcde', 'New issue from this markup') : t('bimcde', 'New issue from this view'), attrs: { type: 'submit', 'data-tool': 'issue-create' } }))
		this.el.append(form)
		if (this.message !== '') {
			this.el.append(h('p', { class: 'bimcde-hint', text: this.message, attrs: { role: 'status', 'data-role': 'issue-message' } }))
		}
		if (this.error !== '') {
			this.el.append(h('p', { class: 'bimcde-hint bimcde-hint--error', text: this.error }))
			return
		}
		if (this.topics.length === 0) {
			this.el.append(h('p', { class: 'bimcde-hint', text: t('bimcde', 'There are no issues in this project yet.') }))
			return
		}
		const list = h('ul', { class: 'bimcde-models', attrs: { 'data-role': 'issue-list' } })
		for (const topic of this.topics) {
			list.append(this.row(topic))
		}
		this.el.append(list)
	}

	private row(topic: Topic): HTMLElement {
		const open = this.expanded === topic.guid
		const head = h('button', {
			class: 'bimcde-issue__head',
			attrs: { type: 'button', 'aria-expanded': String(open), 'data-issue': topic.guid },
			on: { click: () => void this.expand(open ? null : topic.guid) },
		}, h('strong', { text: topic.server_assigned_id }), ' ', h('span', { text: topic.title }), ' ', h('small', { text: statusLabel(topic.topic_status) }))
		const li = h('li', { class: 'bimcde-issue' }, head)
		if (open) {
			const vps = (this.viewpoints.get(topic.guid) ?? []).filter((v) => v.kind === this.options.adapter.kind)
			const thumbs = h('div', { class: 'bimcde-issue__thumbs' })
			for (const vp of vps) {
				thumbs.append(h('button', {
					class: 'bimcde-issue__thumb',
					attrs: { type: 'button', 'data-viewpoint': vp.guid, 'aria-label': t('bimcde', 'Open viewpoint') },
					on: { click: () => void this.open(topic.guid, vp.guid) },
				}, vp.snapshot
					? h('img', { attrs: { src: bcf.snapshotUrl(this.options.project(), topic.guid, vp.guid), alt: '' } })
					: h('span', { text: t('bimcde', 'Viewpoint') })))
			}
			if (vps.length === 0) {
				thumbs.append(h('small', { text: this.options.adapter.kind === 'pdf' ? t('bimcde', 'No PDF markups yet.') : t('bimcde', 'No 3D viewpoints yet.') }))
			}
			li.append(thumbs, h('button', {
				class: 'bimcde-btn',
				text: this.options.adapter.kind === 'pdf' ? t('bimcde', 'Add current markup') : t('bimcde', 'Add current view'),
				attrs: { type: 'button', 'data-tool': 'issue-add-viewpoint' },
				on: { click: () => void this.addViewpoint(topic) },
			}))
		}
		return li
	}
}
