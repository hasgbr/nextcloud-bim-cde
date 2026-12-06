/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Criação de elementos DOM sem framework (o visualizador não carrega o Vue para manter o bundle
 * pequeno). Texto sempre entra como `textContent`/nó de texto: nada é interpretado como HTML,
 * então nomes e propriedades vindos do IFC não podem injetar marcação.
 */

type Child = Node | string | null | undefined | false

export interface ElOptions {
	class?: string
	text?: string
	/** Atributos (`data-*`, `aria-*`, `type`, `title`…). */
	attrs?: Record<string, string>
	on?: Record<string, (event: Event) => void>
}

/**
 * Cria um elemento.
 *
 * @param tag nome da tag
 * @param options classe, texto, atributos e ouvintes
 * @param children filhos (texto vira nó de texto; falsos são ignorados)
 */
export function h<K extends keyof HTMLElementTagNameMap>(tag: K, options: ElOptions = {}, ...children: Child[]): HTMLElementTagNameMap[K] {
	const el = document.createElement(tag)
	if (options.class) {
		el.className = options.class
	}
	if (options.text !== undefined) {
		el.textContent = options.text
	}
	for (const [name, value] of Object.entries(options.attrs ?? {})) {
		el.setAttribute(name, value)
	}
	for (const [event, listener] of Object.entries(options.on ?? {})) {
		el.addEventListener(event, listener)
	}
	for (const child of children) {
		if (child) {
			el.append(child)
		}
	}
	return el
}

/**
 * Botão de texto da barra de ferramentas.
 *
 * @param label texto (já traduzido)
 * @param onClick ação
 * @param tool identificador estável para os testes e2e (`data-tool`)
 */
export function button(label: string, onClick: () => void, tool?: string): HTMLButtonElement {
	return h('button', {
		class: 'bimcde-btn',
		text: label,
		attrs: { type: 'button', ...(tool ? { 'data-tool': tool } : {}) },
		on: { click: onClick },
	})
}

/**
 * Esvazia um elemento.
 *
 * @param el elemento a esvaziar
 */
export function clear(el: HTMLElement): void {
	el.replaceChildren()
}

/**
 * Tamanho de arquivo legível.
 *
 * @param bytes tamanho em bytes
 */
export function formatSize(bytes: number): string {
	if (bytes < 1024) {
		return `${bytes} B`
	}
	if (bytes < 1024 * 1024) {
		return `${(bytes / 1024).toFixed(0)} kB`
	}
	return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}
