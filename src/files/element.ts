/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Custom Element da aba "CDE" (a barra lateral do Files exige um Web Component; ver
 * docs/research/nc35-frontend.md §3.1). O elemento monta um app Vue na própria árvore (sem shadow
 * DOM), para herdar os estilos globais do Nextcloud. A barra lateral entrega `node`, `active`,
 * `folder` e `view` como propriedades do elemento.
 */
import type { App } from 'vue'

import { createApp, h, shallowReactive } from 'vue'
import SidebarTab from './SidebarTab.vue'

interface SidebarState {
	node?: { fileid?: number }
	active: boolean
}

/**
 * Registra o Custom Element (idempotente).
 *
 * @param tagName nome do elemento; deve começar com o id do app
 */
export function defineSidebarElement(tagName: string): void {
	if (customElements.get(tagName)) {
		return
	}
	class BimcdeSidebarTab extends HTMLElement {
		private readonly state: SidebarState = shallowReactive({ node: undefined, active: false })
		private app?: App

		get node() {
			return this.state.node
		}

		set node(value) {
			this.state.node = value
		}

		get active() {
			return this.state.active
		}

		set active(value: boolean) {
			this.state.active = value
		}

		connectedCallback(): void {
			if (this.app) {
				return
			}
			const state = this.state
			this.app = createApp({ render: () => h(SidebarTab, { node: state.node, active: state.active }) })
			this.app.mount(this)
		}

		disconnectedCallback(): void {
			this.app?.unmount()
			this.app = undefined
		}
	}
	customElements.define(tagName, BimcdeSidebarTab)
}
