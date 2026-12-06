/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Ferramentas de marcação sobre as páginas do PDF (etapa 3.5): pino, retângulo, nuvem, seta e
 * texto. Guarda o **rascunho** (o que o usuário está desenhando, numa única página) e a marcação
 * **aberta** de um ponto de vista salvo (somente leitura), e desenha os dois na camada SVG de cada
 * página.
 *
 * Os pontos são gravados no espaço normalizado e sem rotação da página (ver `markupMath.ts`).
 */
import type { MarkupTool, Point, Shape } from './markupMath.ts'

import { fromDisplayed, isDrag, POINTS_PER_TOOL } from './markupMath.ts'
import { DEFAULT_COLOR, shapeElement } from './markupSvg.ts'

/** O que a camada precisa saber de cada página (quem a desenha é o `PdfViewer`). */
export interface PageSurface {
	/** Contêiner da página como exibida (recebe os eventos do ponteiro). */
	wrap: HTMLElement
	/** Grupo SVG em espaço sem rotação onde as marcações são desenhadas. */
	layer: SVGGElement | null
	/** Rotação total exibida (a do arquivo mais a escolhida). */
	rotation: number
	/** Largura/altura da página sem rotação. */
	aspect: number
}

export interface MarkupLayerOptions {
	surface: (page: number) => PageSurface | undefined
	/** Quantidade de páginas do documento. */
	pageCount: () => number
	/** Avisa quando o rascunho ou a ferramenta mudam. */
	onChange: () => void
}

export class MarkupLayer {
	tool: MarkupTool | null = null
	color = DEFAULT_COLOR
	/** Texto que a ferramenta de texto vai gravar no próximo clique. */
	text = ''
	/** O que o usuário desenhou (todas as marcações de uma só página). */
	draft: { page: number, shapes: Shape[] } | null = null
	/** Marcação de um ponto de vista aberto (não editável). */
	opened: { page: number, shapes: Shape[] } | null = null
	private preview: { page: number, shape: Shape } | null = null
	private start: { page: number, point: Point } | null = null

	constructor(private readonly options: MarkupLayerOptions) {}

	/** Quantidade de marcações no rascunho. */
	get count(): number {
		return this.draft?.shapes.length ?? 0
	}

	/**
	 * Escolhe a ferramenta (a mesma de novo a desliga).
	 *
	 * @param tool ferramenta, ou null para nenhuma
	 */
	setTool(tool: MarkupTool | null): void {
		this.tool = tool === this.tool ? null : tool
		this.start = null
		this.preview = null
		this.options.onChange()
	}

	/** Apaga o rascunho. */
	clear(): void {
		this.draft = null
		this.preview = null
		this.start = null
		this.renderAll()
		this.options.onChange()
	}

	/** Remove a última marcação do rascunho. */
	undo(): void {
		if (this.draft) {
			this.draft.shapes.pop()
			if (this.draft.shapes.length === 0) {
				this.draft = null
			}
		}
		this.renderAll()
		this.options.onChange()
	}

	/**
	 * Mostra a marcação de um ponto de vista salvo.
	 *
	 * @param page página
	 * @param shapes marcações dela (null limpa)
	 */
	open(page: number, shapes: Shape[] | null): void {
		this.opened = shapes === null ? null : { page, shapes }
		this.renderAll()
	}

	/**
	 * Liga os eventos do ponteiro a uma página.
	 *
	 * @param page número da página
	 * @param wrap contêiner dela
	 */
	bind(page: number, wrap: HTMLElement): void {
		wrap.addEventListener('pointerdown', (event) => this.down(page, event))
		wrap.addEventListener('pointermove', (event) => this.move(page, event))
		wrap.addEventListener('pointerup', (event) => this.up(page, event))
		wrap.addEventListener('pointercancel', () => {
			this.start = null
			this.preview = null
			this.renderAll()
		})
	}

	/** Redesenha a camada de todas as páginas (depois de zoom, rotação ou mudança do rascunho). */
	renderAll(): void {
		for (let page = 1; page <= this.options.pageCount(); page++) {
			this.renderPage(page)
		}
	}

	/**
	 * Desenha a camada de uma página.
	 *
	 * @param page número da página
	 */
	renderPage(page: number): void {
		const surface = this.options.surface(page)
		if (!surface?.layer) {
			return
		}
		surface.layer.replaceChildren()
		const shapes: Shape[] = [
			...(this.opened?.page === page ? this.opened.shapes : []),
			...(this.draft?.page === page ? this.draft.shapes : []),
			...(this.preview?.page === page ? [this.preview.shape] : []),
		]
		for (const shape of shapes) {
			const node = shapeElement(shape, surface.aspect)
			if (node) {
				surface.layer.append(node)
			}
		}
	}

	private pointOf(page: number, event: PointerEvent): Point | null {
		const surface = this.options.surface(page)
		if (!surface) {
			return null
		}
		const box = surface.wrap.getBoundingClientRect()
		if (box.width === 0 || box.height === 0) {
			return null
		}
		const u = Math.min(1, Math.max(0, (event.clientX - box.left) / box.width))
		const v = Math.min(1, Math.max(0, (event.clientY - box.top) / box.height))
		const p = fromDisplayed(u, v, surface.rotation)
		return { x: Math.round(p.x * 10000) / 10000, y: Math.round(p.y * 10000) / 10000 }
	}

	private down(page: number, event: PointerEvent): void {
		if (this.tool === null || event.button !== 0) {
			return
		}
		const point = this.pointOf(page, event)
		if (point === null) {
			return
		}
		event.preventDefault()
		if (POINTS_PER_TOOL[this.tool] === 1) {
			this.commit(page, { type: this.tool, points: [point], ...(this.tool === 'text' ? { text: this.text.trim() } : {}), color: this.color })
			return
		}
		this.start = { page, point }
		;(event.currentTarget as HTMLElement).setPointerCapture?.(event.pointerId)
	}

	private move(page: number, event: PointerEvent): void {
		if (this.tool === null || this.start?.page !== page) {
			return
		}
		const point = this.pointOf(page, event)
		if (point !== null) {
			this.preview = { page, shape: { type: this.tool, points: [this.start.point, point], color: this.color } }
			this.renderPage(page)
		}
	}

	private up(page: number, event: PointerEvent): void {
		if (this.tool === null || this.start?.page !== page) {
			return
		}
		const from = this.start.point
		const to = this.pointOf(page, event)
		this.start = null
		this.preview = null
		if (to !== null && isDrag(from, to)) {
			this.commit(page, { type: this.tool, points: [from, to], color: this.color })
		} else {
			this.renderPage(page)
		}
	}

	private commit(page: number, shape: Shape): void {
		// o texto sem conteúdo não vira marcação
		if (shape.type === 'text' && !shape.text) {
			this.options.onChange()
			return
		}
		// um ponto de vista tem uma página só: marcar em outra começa um rascunho novo
		if (this.draft === null || this.draft.page !== page) {
			const previous = this.draft?.page
			this.draft = { page, shapes: [] }
			if (previous !== undefined) {
				this.renderPage(previous)
			}
		}
		this.draft.shapes.push(shape)
		this.renderPage(page)
		this.options.onChange()
	}
}
