/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Visualizador de PDF e imagens (etapa 2.4), em DOM puro sobre o pdf.js.
 *
 * - Páginas desenhadas sob demanda (IntersectionObserver), em resolução do dispositivo.
 * - Camada de texto selecionável (busca com destaque) e uma camada SVG por página, em coordenadas
 *   normalizadas 0..1 do espaço **sem rotação**, onde as marcações da fase 3 serão desenhadas.
 * - Modo imagem (JPG/PNG) e comparação de duas revisões (diferença ou sobreposição).
 *
 * Os atributos `data-*` da raiz expõem o estado para os testes e2e.
 */
import type { PDFDocumentLoadingTask, PDFDocumentProxy, PDFPageProxy, RenderTask } from 'pdfjs-dist'
import type { FileApi } from '../services/fileApi.ts'
import type { MarkupTool, NormRect, Shape } from './markupMath.ts'

import { t } from '@nextcloud/l10n'
import { getDocument, GlobalWorkerOptions, TextLayer } from 'pdfjs-dist'
import { button, clear, h } from '../ui/dom.ts'
import { MarkupLayer } from './MarkupLayer.ts'
import { boundsOf, MARKUP_TOOLS, toDisplayed } from './markupMath.ts'
import {
	canvasRatio,
	clampZoom,
	fitWidthZoom,
	foldText,
	movePage,
	normalizeRotation,
	overlayTransform,
	searchPages,
	stepZoom,
} from './pdfMath.ts'

/** Pontos PDF (1/72") → px CSS (96 dpi): com zoom 1 a página aparece no tamanho de papel. */
const CSS_UNITS = 96 / 72
const SVG_NS = 'http://www.w3.org/2000/svg'
const THUMB_WIDTH = 120

export interface PdfSource {
	fileId: number
	name: string
}

export interface PdfViewerOptions {
	/** URL base dos arquivos de `js/vendor` (worker, fontes e CMaps do pdf.js). */
	assetBase: string
	files: FileApi
}

interface PageView {
	number: number
	page: PDFPageProxy
	wrap: HTMLElement
	canvas: HTMLCanvasElement
	text: HTMLElement
	overlay: SVGSVGElement
	/** Grupo (em espaço sem rotação) onde as marcações são desenhadas. */
	layer: SVGGElement | null
	task: RenderTask | null
	/** `zoom|rotação` com que o canvas foi desenhado; vazio = ainda não desenhado. */
	drawn: string
}

type CompareMode = 'difference' | 'overlay'

/**
 * Erro de cancelamento do pdf.js (acontece ao girar ou dar zoom no meio de um desenho).
 *
 * @param error erro capturado
 */
function isCancelled(error: unknown): boolean {
	return error instanceof Error && error.name === 'RenderingCancelledException'
}

export class PdfViewer {
	private doc: PDFDocumentProxy | null = null
	private compareDoc: PDFDocumentProxy | null = null
	/** Tarefas de carga: é nelas que ficam `destroy()` (libera o worker) do documento. */
	private readonly tasks: PDFDocumentLoadingTask[] = []
	private views: PageView[] = []
	private thumbs: HTMLCanvasElement[] = []
	private zoom = 1
	private rotation = 0
	private current = 1
	private observer: IntersectionObserver | null = null
	private readonly visible = new Set<PageView>()
	private pageTexts: string[] | null = null
	private query = ''
	private hits: Array<{ page: number, count: number }> = []
	private hitCursor = 0
	private compareMode: CompareMode = 'difference'
	private compareOn = false
	private compareToken = 0
	private imageUrl: string | null = null
	private imageSize = { width: 0, height: 0 }
	private mainFileId = 0
	/** Ferramentas de marcação (rascunho e marcação aberta). */
	readonly markup: MarkupLayer
	private markupButtons = new Map<MarkupTool, HTMLButtonElement>()
	private markupText!: HTMLInputElement

	private scroller!: HTMLElement
	private sidebar!: HTMLElement
	private compareView!: HTMLElement
	private compareCanvas!: HTMLCanvasElement
	private pageInput!: HTMLInputElement
	private pageTotal!: HTMLElement
	private zoomLabel!: HTMLElement
	private searchInput!: HTMLInputElement
	private searchInfo!: HTMLElement
	private compareControls!: HTMLElement
	private opacity!: HTMLInputElement
	private message!: HTMLElement

	constructor(private readonly root: HTMLElement, private readonly options: PdfViewerOptions) {
		GlobalWorkerOptions.workerSrc = `${options.assetBase}/pdf.worker.mjs`
		this.markup = new MarkupLayer({
			pageCount: () => this.views.length,
			onChange: () => this.syncMarkupState(),
			surface: (page) => {
				const view = this.views[page - 1]
				if (!view) {
					return undefined
				}
				const unrotated = view.page.getViewport({ scale: 1, rotation: 0 })
				return { wrap: view.wrap, layer: view.layer, rotation: view.page.rotate + this.rotation, aspect: unrotated.width / unrotated.height }
			},
		})
	}

	/**
	 * Abre o primeiro arquivo (PDF ou imagem); um segundo PDF habilita a comparação de revisões.
	 *
	 * @param sources arquivos a abrir (o primeiro é o principal)
	 * @param kind tipo do primeiro arquivo
	 */
	async open(sources: PdfSource[], kind: 'pdf' | 'image'): Promise<void> {
		this.build(kind)
		this.mainFileId = sources[0].fileId
		this.root.dataset.pdfMode = kind
		this.root.dataset.pdfState = 'loading'
		this.say(t('bimcde', 'Loading…'))
		try {
			const main = await this.options.files.fetchContent(sources[0].fileId)
			if (kind === 'image') {
				await this.showImage(main.data, sources[0].name)
			} else {
				this.doc = await this.load(main.data)
				await this.createPages()
				if (sources.length > 1) {
					await this.enableCompare(sources[1])
				}
			}
			this.root.dataset.pdfState = 'ready'
			this.say('')
		} catch (error) {
			this.root.dataset.pdfState = 'error'
			this.root.dataset.pdfError = error instanceof Error ? error.message : String(error)
			this.say(t('bimcde', 'The file could not be opened.'), true)
		}
	}

	/**
	 * Camada SVG de uma página (viewBox 0..1, espaço sem rotação) para desenhar marcações.
	 *
	 * @param page número da página (a partir de 1)
	 */
	overlayOf(page: number): SVGSVGElement | undefined {
		return this.views[page - 1]?.overlay
	}

	/** Id do arquivo principal aberto. */
	get fileId(): number {
		return this.mainFileId
	}

	/** Número de páginas (0 enquanto não abriu ou se é imagem). */
	get pageCount(): number {
		return this.views.length
	}

	/**
	 * Rola até uma página.
	 *
	 * @param page número da página (a partir de 1)
	 */
	showPage(page: number): void {
		this.goTo(page)
	}

	/**
	 * Marcação do rascunho como ponto de vista: página, região, formas e uma imagem da região.
	 *
	 * @param maxWidth largura máxima da imagem, em px
	 * @return null se não há nada marcado
	 */
	async captureMarkup(maxWidth = 800): Promise<{ page: number, rect: NormRect, shapes: Shape[], snapshot: string } | null> {
		const draft = this.markup.draft
		if (draft === null || draft.shapes.length === 0) {
			return null
		}
		const rect = boundsOf(draft.shapes)
		const snapshot = await this.snapshotOf(draft.page, rect, maxWidth)
		return { page: draft.page, rect, shapes: draft.shapes.map((s) => ({ ...s, points: s.points.map((p) => ({ ...p })) })), snapshot }
	}

	/**
	 * Imagem PNG (base64, sem prefixo) de uma região da página, com as marcações por cima.
	 *
	 * @param page número da página
	 * @param rect região, em espaço normalizado e sem rotação
	 * @param maxWidth largura máxima em px
	 */
	private async snapshotOf(page: number, rect: NormRect, maxWidth: number): Promise<string> {
		const view = this.views[page - 1]
		if (!view) {
			throw new Error('page not found')
		}
		// a página precisa estar desenhada no zoom e na rotação atuais
		this.goTo(page)
		await this.renderPage(view)
		await view.task?.promise.catch(() => undefined)
		const width = view.canvas.width
		const height = view.canvas.height
		const page2d = document.createElement('canvas')
		page2d.width = width
		page2d.height = height
		const ctx = page2d.getContext('2d')!
		ctx.fillStyle = '#ffffff'
		ctx.fillRect(0, 0, width, height)
		ctx.drawImage(view.canvas, 0, 0)
		if (view.layer) {
			const svg = document.createElementNS(SVG_NS, 'svg')
			svg.setAttribute('xmlns', SVG_NS)
			svg.setAttribute('viewBox', '0 0 1 1')
			svg.setAttribute('width', String(width))
			svg.setAttribute('height', String(height))
			svg.setAttribute('preserveAspectRatio', 'none')
			svg.append(view.layer.cloneNode(true))
			const image = new Image()
			await new Promise<void>((resolve, reject) => {
				image.onload = () => resolve()
				image.onerror = () => reject(new Error('markup image failed'))
				image.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(new XMLSerializer().serializeToString(svg))
			})
			ctx.drawImage(image, 0, 0, width, height)
		}
		// a região está no espaço sem rotação: leva os cantos para a página como exibida
		const rotation = view.page.rotate + this.rotation
		const a = toDisplayed({ x: rect.x, y: rect.y }, rotation)
		const b = toDisplayed({ x: rect.x + rect.w, y: rect.y + rect.h }, rotation)
		const sx = Math.min(a.x, b.x) * width
		const sy = Math.min(a.y, b.y) * height
		const sw = Math.max(1, Math.abs(a.x - b.x) * width)
		const sh = Math.max(1, Math.abs(a.y - b.y) * height)
		const scale = Math.min(1, maxWidth / sw)
		const out = document.createElement('canvas')
		out.width = Math.max(1, Math.round(sw * scale))
		out.height = Math.max(1, Math.round(sh * scale))
		out.getContext('2d')!.drawImage(page2d, sx, sy, sw, sh, 0, 0, out.width, out.height)
		return out.toDataURL('image/png').replace(/^data:image\/png;base64,/, '')
	}

	/** Libera o documento, o worker e as URLs temporárias. */
	dispose(): void {
		this.observer?.disconnect()
		for (const view of this.views) {
			view.task?.cancel()
		}
		for (const task of this.tasks) {
			void task.destroy()
		}
		this.tasks.length = 0
		if (this.imageUrl) {
			URL.revokeObjectURL(this.imageUrl)
		}
		this.doc = null
		this.compareDoc = null
		this.views = []
	}

	// ----- montagem da interface -----

	private build(kind: 'pdf' | 'image'): void {
		clear(this.root)
		this.root.classList.add('bimcde-pdf')
		const isPdf = kind === 'pdf'

		this.pageInput = h('input', {
			class: 'bimcde-pdf__page-input',
			attrs: { type: 'number', min: '1', value: '1', 'aria-label': t('bimcde', 'Page'), 'data-tool': 'pdf-page' },
			on: { change: () => this.goTo(Number(this.pageInput.value)) },
		})
		this.pageTotal = h('span', { class: 'bimcde-pdf__page-total', text: '/ 1' })
		this.zoomLabel = h('span', { class: 'bimcde-pdf__zoom', text: '100%', attrs: { 'aria-live': 'polite' } })
		this.searchInput = h('input', {
			class: 'bimcde-pdf__search',
			attrs: { type: 'search', placeholder: t('bimcde', 'Search in the document'), 'aria-label': t('bimcde', 'Search in the document'), 'data-tool': 'pdf-search' },
			on: { keydown: (event) => {
				if ((event as KeyboardEvent).key === 'Enter') {
					void this.search(this.searchInput.value)
				}
			} },
		})
		this.searchInfo = h('span', { class: 'bimcde-pdf__search-info', attrs: { 'aria-live': 'polite' } })
		this.opacity = h('input', {
			attrs: { type: 'range', min: '0', max: '1', step: '0.05', value: '0.5', 'aria-label': t('bimcde', 'Opacity of the second revision'), 'data-tool': 'pdf-compare-opacity' },
			on: { input: () => void this.renderCompare() },
		})
		this.compareControls = h(
			'span',
			{ class: 'bimcde-pdf__compare-controls' },
			button(t('bimcde', 'Difference'), () => this.setCompareMode('difference'), 'pdf-compare-difference'),
			button(t('bimcde', 'Overlay'), () => this.setCompareMode('overlay'), 'pdf-compare-overlay'),
			this.opacity,
		)
		this.compareControls.hidden = true

		const toolbar = h(
			'div',
			{ class: 'bimcde-toolbar bimcde-pdf__toolbar', attrs: { role: 'toolbar', 'aria-label': t('bimcde', 'Viewer tools') } },
			isPdf && button(t('bimcde', 'Thumbnails'), () => this.toggleThumbnails(), 'pdf-thumbs'),
			isPdf && button(t('bimcde', 'Previous page'), () => this.goTo(movePage(this.current, -1, this.views.length)), 'pdf-prev'),
			isPdf && this.pageInput,
			isPdf && this.pageTotal,
			isPdf && button(t('bimcde', 'Next page'), () => this.goTo(movePage(this.current, 1, this.views.length)), 'pdf-next'),
			h('span', { class: 'bimcde-toolbar__sep' }),
			button(t('bimcde', 'Zoom out'), () => this.setZoom(stepZoom(this.zoom, -1)), 'pdf-zoom-out'),
			this.zoomLabel,
			button(t('bimcde', 'Zoom in'), () => this.setZoom(stepZoom(this.zoom, 1)), 'pdf-zoom-in'),
			button(t('bimcde', 'Fit to width'), () => this.fitWidth(), 'pdf-fit'),
			button(t('bimcde', 'Rotate'), () => this.setRotation(this.rotation + 90), 'pdf-rotate'),
			isPdf && h('span', { class: 'bimcde-toolbar__sep' }),
			isPdf && this.searchInput,
			isPdf && button(t('bimcde', 'Previous match'), () => this.stepHit(-1), 'pdf-hit-prev'),
			isPdf && button(t('bimcde', 'Next match'), () => this.stepHit(1), 'pdf-hit-next'),
			isPdf && this.searchInfo,
			isPdf && this.compareButton(),
			this.compareControls,
			isPdf && h('span', { class: 'bimcde-toolbar__sep' }),
			isPdf && this.markupToolbar(),
		)

		this.sidebar = h('div', { class: 'bimcde-pdf__thumbs', attrs: { 'aria-label': t('bimcde', 'Thumbnails') } })
		this.sidebar.hidden = true
		this.scroller = h('div', { class: 'bimcde-pdf__scroller', attrs: { tabindex: '0' } })
		this.compareCanvas = h('canvas', { class: 'bimcde-pdf__compare-canvas' })
		this.compareView = h('div', { class: 'bimcde-pdf__compare' }, this.compareCanvas)
		this.compareView.hidden = true
		this.message = h('div', { class: 'bimcde-pdf__message', attrs: { role: 'status', 'aria-live': 'polite' } })

		this.root.append(toolbar, h('div', { class: 'bimcde-pdf__body' }, this.sidebar, this.scroller, this.compareView), this.message)
		this.scroller.addEventListener('scroll', () => this.onScroll(), { passive: true })
		// com a página pedida (miniatura, link, marcação) a rolagem programática não deve trocá-la
		for (const type of ['wheel', 'touchmove', 'pointerdown', 'keydown']) {
			this.scroller.addEventListener(type, () => {
				this.pinned = false
			}, { passive: true })
		}
		this.root.dataset.zoom = String(this.zoom)
		this.root.dataset.rotation = '0'
		this.root.dataset.compare = 'off'
	}

	/** Botões das ferramentas de marcação, cor, texto da nota, desfazer e limpar. */
	private markupToolbar(): HTMLElement {
		const labels: Record<MarkupTool, string> = {
			pin: t('bimcde', 'Pin'),
			rect: t('bimcde', 'Rectangle'),
			cloud: t('bimcde', 'Cloud'),
			arrow: t('bimcde', 'Arrow'),
			text: t('bimcde', 'Note'),
		}
		const group = h('span', { class: 'bimcde-pdf__markup', attrs: { role: 'group', 'aria-label': t('bimcde', 'Markup') } })
		for (const tool of MARKUP_TOOLS) {
			const b = button(labels[tool], () => this.markup.setTool(tool), `markup-${tool}`)
			b.setAttribute('aria-pressed', 'false')
			this.markupButtons.set(tool, b)
			group.append(b)
		}
		this.markupText = h('input', {
			class: 'bimcde-pdf__search',
			attrs: { type: 'text', maxlength: '120', placeholder: t('bimcde', 'Text of the note'), 'aria-label': t('bimcde', 'Text of the note'), 'data-tool': 'markup-note-text' },
			on: { input: () => {
				this.markup.text = this.markupText.value
			} },
		})
		const color = h('input', {
			attrs: { type: 'color', value: '#e5231b', 'aria-label': t('bimcde', 'Markup colour'), 'data-tool': 'markup-color' },
			on: { input: () => {
				this.markup.color = color.value.replace('#', '').toUpperCase()
			} },
		})
		group.append(
			this.markupText,
			color,
			button(t('bimcde', 'Undo'), () => this.markup.undo(), 'markup-undo'),
			button(t('bimcde', 'Clear markup'), () => this.markup.clear(), 'markup-clear'),
		)
		return group
	}

	/** Reflete a ferramenta e o rascunho na interface e nos atributos de teste. */
	private syncMarkupState(): void {
		for (const [tool, b] of this.markupButtons) {
			b.setAttribute('aria-pressed', String(this.markup.tool === tool))
		}
		this.root.classList.toggle('bimcde-pdf--marking', this.markup.tool !== null)
		this.root.dataset.markupTool = this.markup.tool ?? ''
		this.root.dataset.markupCount = String(this.markup.count)
		this.root.dataset.markupPage = String(this.markup.draft?.page ?? 0)
	}

	private compareButton(): HTMLButtonElement {
		const el = button(t('bimcde', 'Compare revisions'), () => void this.toggleCompare(), 'pdf-compare')
		el.hidden = true
		el.setAttribute('aria-pressed', 'false')
		return el
	}

	private say(text: string, error = false): void {
		this.message.textContent = text
		this.message.classList.toggle('bimcde-pdf__message--error', error)
		this.message.hidden = text === ''
	}

	// ----- PDF -----

	private load(data: Uint8Array): Promise<PDFDocumentProxy> {
		const base = this.options.assetBase
		const task = getDocument({
			data,
			standardFontDataUrl: `${base}/pdfjs/standard_fonts/`,
			cMapUrl: `${base}/pdfjs/cmaps/`,
			cMapPacked: true,
			wasmUrl: `${base}/pdfjs/wasm/`,
		})
		this.tasks.push(task)
		return task.promise
	}

	private async createPages(): Promise<void> {
		const doc = this.doc
		if (!doc) {
			return
		}
		const pages = await Promise.all(Array.from({ length: doc.numPages }, (_, index) => doc.getPage(index + 1)))
		this.observer = new IntersectionObserver((entries) => {
			for (const entry of entries) {
				const view = this.views[Number((entry.target as HTMLElement).dataset.page) - 1]
				if (!view) {
					continue
				}
				if (entry.isIntersecting) {
					this.visible.add(view)
					void this.renderPage(view)
				} else {
					this.visible.delete(view)
				}
			}
		}, { root: this.scroller, rootMargin: '300px 0px' })

		this.views = pages.map((page, index) => {
			const canvas = h('canvas', { class: 'bimcde-pdf__canvas' })
			const text = h('div', { class: 'bimcde-pdf__text' })
			const overlay = document.createElementNS(SVG_NS, 'svg')
			overlay.setAttribute('class', 'bimcde-pdf__overlay')
			overlay.setAttribute('viewBox', '0 0 1 1')
			overlay.setAttribute('preserveAspectRatio', 'none')
			const wrap = h('div', { class: 'bimcde-pdf__page', attrs: { 'data-page': String(index + 1) } }, canvas, text, overlay)
			this.scroller.append(wrap)
			this.markup.bind(index + 1, wrap)
			return { number: index + 1, page, wrap, canvas, text, overlay, layer: null, task: null, drawn: '' }
		})
		this.layout()
		for (const view of this.views) {
			this.observer.observe(view.wrap)
		}
		this.pageTotal.textContent = `/ ${this.views.length}`
		this.pageInput.max = String(this.views.length)
		this.root.dataset.pages = String(this.views.length)
		this.root.dataset.page = '1'
		this.createThumbnails()
		// a primeira vista já abre ajustada à largura, que é o que se espera de uma prancha
		this.fitWidth()
	}

	private viewportOf(view: PageView, scale = this.zoom * CSS_UNITS) {
		return view.page.getViewport({ scale, rotation: (view.page.rotate + this.rotation) % 360 })
	}

	/** Dimensiona os contêineres de página (o canvas só é desenhado quando visível). */
	private layout(): void {
		for (const view of this.views) {
			const viewport = this.viewportOf(view)
			view.wrap.style.width = `${Math.floor(viewport.width)}px`
			view.wrap.style.height = `${Math.floor(viewport.height)}px`
			view.overlay.replaceChildren()
			const group = document.createElementNS(SVG_NS, 'g')
			group.setAttribute('class', 'bimcde-pdf__overlay-layer')
			group.setAttribute('transform', overlayTransform(view.page.rotate + this.rotation))
			view.overlay.append(group)
			view.layer = group
		}
		this.markup.renderAll()
		this.root.dataset.zoom = String(this.zoom)
		this.root.dataset.rotation = String(this.rotation)
		this.zoomLabel.textContent = `${Math.round(this.zoom * 100)}%`
	}

	private async renderPage(view: PageView): Promise<void> {
		const key = `${this.zoom}|${this.rotation}`
		if (view.drawn === key) {
			return
		}
		view.drawn = key
		view.task?.cancel()
		const viewport = this.viewportOf(view)
		const ratio = canvasRatio(viewport.width, viewport.height, window.devicePixelRatio || 1)
		view.canvas.width = Math.floor(viewport.width * ratio)
		view.canvas.height = Math.floor(viewport.height * ratio)
		view.canvas.style.width = `${Math.floor(viewport.width)}px`
		view.canvas.style.height = `${Math.floor(viewport.height)}px`
		try {
			view.task = view.page.render({
				canvas: view.canvas,
				viewport,
				transform: ratio === 1 ? undefined : [ratio, 0, 0, ratio, 0, 0],
			})
			await view.task.promise
			view.wrap.dataset.rendered = 'true'
			await this.renderText(view, viewport)
		} catch (error) {
			if (!isCancelled(error)) {
				view.drawn = ''
				this.root.dataset.pdfError = error instanceof Error ? error.message : String(error)
			}
		}
	}

	private async renderText(view: PageView, viewport: ReturnType<PdfViewer['viewportOf']>): Promise<void> {
		clear(view.text)
		const layer = new TextLayer({ textContentSource: view.page.streamTextContent(), container: view.text, viewport })
		await layer.render()
		this.highlight(view)
	}

	/**
	 * Marca os trechos de texto que contêm o termo buscado.
	 *
	 * @param view página a marcar
	 */
	private highlight(view: PageView): void {
		const needle = foldText(this.query.trim())
		for (const span of view.text.querySelectorAll('span')) {
			span.classList.toggle('bimcde-pdf__hit', needle !== '' && foldText(span.textContent ?? '').includes(needle))
		}
	}

	private setZoom(zoom: number): void {
		const next = clampZoom(zoom)
		if (next === this.zoom) {
			return
		}
		this.zoom = next
		this.autoFit = false
		this.refresh()
	}

	private setRotation(degrees: number): void {
		this.rotation = normalizeRotation(degrees)
		this.refresh()
	}

	/** Verdadeiro enquanto o zoom é o do ajuste à largura (o usuário ainda não o mexeu). */
	private autoFit = true

	/** Reajusta à largura se o usuário ainda não mexeu no zoom (o layout pode ter mudado). */
	refitIfAuto(): void {
		if (this.autoFit && this.views.length > 0) {
			this.fitWidth()
		}
	}

	private fitWidth(): void {
		this.autoFit = true
		if (this.views.length === 0) {
			this.fitImage()
			return
		}
		const page = this.views[Math.max(0, this.current - 1)].page
		const unrotated = page.getViewport({ scale: CSS_UNITS, rotation: 0 })
		const available = this.scroller.clientWidth - 32
		this.zoom = Math.round(fitWidthZoom(available, unrotated.width, unrotated.height, page.rotate + this.rotation) * 100) / 100
		this.refresh()
	}

	/** Reaplica tamanho e redesenha as páginas visíveis depois de zoom ou rotação. */
	private refresh(): void {
		if (this.imageUrl) {
			this.layoutImage()
			return
		}
		this.layout()
		for (const view of this.views) {
			view.drawn = ''
			delete view.wrap.dataset.rendered
		}
		for (const view of this.visible) {
			void this.renderPage(view)
		}
		if (this.compareOn) {
			void this.renderCompare()
		}
		this.goTo(this.current)
	}

	// ----- navegação e miniaturas -----

	private goTo(page: number): void {
		if (this.views.length === 0) {
			return
		}
		this.current = movePage(page, 0, this.views.length)
		this.pageInput.value = String(this.current)
		this.root.dataset.page = String(this.current)
		if (this.compareOn) {
			void this.renderCompare()
			return
		}
		this.pinned = true
		this.scroller.scrollTop = this.views[this.current - 1].wrap.offsetTop - 8
		this.markThumbnail()
	}

	/** Verdadeiro logo depois de `goTo`: a página corrente é a pedida, não a deduzida da rolagem. */
	private pinned = false

	private onScroll(): void {
		if (this.pinned) {
			return
		}
		const probe = this.scroller.scrollTop + this.scroller.clientHeight / 3
		let found = this.views[0]
		for (const view of this.views) {
			if (view.wrap.offsetTop <= probe) {
				found = view
			}
		}
		if (found && found.number !== this.current) {
			this.current = found.number
			this.pageInput.value = String(this.current)
			this.root.dataset.page = String(this.current)
			this.markThumbnail()
		}
	}

	private toggleThumbnails(): void {
		this.sidebar.hidden = !this.sidebar.hidden
		this.root.dataset.thumbnails = this.sidebar.hidden ? 'off' : 'on'
	}

	private createThumbnails(): void {
		this.thumbs = this.views.map((view) => {
			const canvas = h('canvas', { class: 'bimcde-pdf__thumb-canvas' })
			const item = h('button', {
				class: 'bimcde-pdf__thumb',
				attrs: { type: 'button', 'data-page': String(view.number), 'aria-label': t('bimcde', 'Page {page}', { page: view.number }) },
				on: { click: () => this.goTo(view.number) },
			}, canvas, h('span', { text: String(view.number) }))
			this.sidebar.append(item)
			return canvas
		})
		const watcher = new IntersectionObserver((entries) => {
			for (const entry of entries) {
				if (entry.isIntersecting) {
					watcher.unobserve(entry.target)
					const index = Number((entry.target as HTMLElement).dataset.page) - 1
					void this.renderThumbnail(index)
				}
			}
		}, { root: this.sidebar })
		for (const item of this.sidebar.children) {
			watcher.observe(item)
		}
	}

	private async renderThumbnail(index: number): Promise<void> {
		const view = this.views[index]
		const canvas = this.thumbs[index]
		if (!view || !canvas) {
			return
		}
		const base = view.page.getViewport({ scale: 1, rotation: view.page.rotate })
		const viewport = view.page.getViewport({ scale: THUMB_WIDTH / base.width, rotation: view.page.rotate })
		canvas.width = Math.floor(viewport.width)
		canvas.height = Math.floor(viewport.height)
		try {
			await view.page.render({ canvas, viewport }).promise
		} catch (error) {
			if (!isCancelled(error)) {
				this.root.dataset.pdfError = error instanceof Error ? error.message : String(error)
			}
		}
	}

	private markThumbnail(): void {
		for (const item of this.sidebar.children) {
			item.classList.toggle('bimcde-pdf__thumb--current', (item as HTMLElement).dataset.page === String(this.current))
		}
	}

	// ----- busca -----

	/**
	 * Busca o termo em todas as páginas (sem diferenciar caixa nem acentos) e vai à primeira com resultado.
	 *
	 * @param query termo buscado
	 */
	async search(query: string): Promise<void> {
		this.query = query
		if (query.trim() === '') {
			this.hits = []
			this.searchInfo.textContent = ''
			this.root.dataset.searchTotal = '0'
			this.root.dataset.searchPages = '0'
			this.views.forEach((view) => this.highlight(view))
			return
		}
		if (!this.pageTexts) {
			this.searchInfo.textContent = t('bimcde', 'Searching…')
			this.pageTexts = await this.collectTexts()
		}
		this.hits = searchPages(this.pageTexts, query)
		this.hitCursor = 0
		const total = this.hits.reduce((sum, hit) => sum + hit.count, 0)
		this.root.dataset.searchTotal = String(total)
		this.root.dataset.searchPages = String(this.hits.length)
		this.searchInfo.textContent = total === 0
			? t('bimcde', 'No matches')
			: t('bimcde', 'Matches: {count} · Pages: {pages}', { count: total, pages: this.hits.length })
		this.views.forEach((view) => this.highlight(view))
		if (this.hits.length > 0) {
			this.goTo(this.hits[0].page)
		}
	}

	private stepHit(direction: 1 | -1): void {
		if (this.hits.length === 0) {
			return
		}
		this.hitCursor = (this.hitCursor + direction + this.hits.length) % this.hits.length
		this.goTo(this.hits[this.hitCursor].page)
	}

	private async collectTexts(): Promise<string[]> {
		return Promise.all(this.views.map(async (view) => {
			const content = await view.page.getTextContent()
			return content.items.map((item) => ('str' in item ? item.str : '')).join(' ')
		}))
	}

	// ----- comparação de revisões -----

	private async enableCompare(source: PdfSource): Promise<void> {
		const content = await this.options.files.fetchContent(source.fileId)
		this.compareDoc = await this.load(content.data)
		const toggle = this.root.querySelector<HTMLButtonElement>('[data-tool="pdf-compare"]')
		if (toggle) {
			toggle.hidden = false
		}
	}

	private async toggleCompare(): Promise<void> {
		if (!this.compareDoc) {
			return
		}
		this.compareOn = !this.compareOn
		this.root.dataset.compare = this.compareOn ? 'on' : 'off'
		this.root.querySelector('[data-tool="pdf-compare"]')?.setAttribute('aria-pressed', String(this.compareOn))
		this.scroller.hidden = this.compareOn
		this.compareView.hidden = !this.compareOn
		this.compareControls.hidden = !this.compareOn
		if (this.compareOn) {
			await this.renderCompare()
		} else {
			this.goTo(this.current)
		}
	}

	private setCompareMode(mode: CompareMode): void {
		this.compareMode = mode
		void this.renderCompare()
	}

	/** Desenha a página atual das duas revisões, uma sobre a outra, no mesmo canvas. */
	private async renderCompare(): Promise<void> {
		const first = this.doc
		const second = this.compareDoc
		if (!this.compareOn || !first || !second) {
			return
		}
		const token = ++this.compareToken
		const pageNumber = this.current
		const pageA = await first.getPage(pageNumber)
		const pageB = await second.getPage(Math.min(pageNumber, second.numPages))
		const viewportA = pageA.getViewport({ scale: this.zoom * CSS_UNITS, rotation: (pageA.rotate + this.rotation) % 360 })
		// a segunda revisão é escalada para a largura da primeira, mesmo que o papel mude
		const widthB = pageB.getViewport({ scale: 1, rotation: (pageB.rotate + this.rotation) % 360 }).width
		const viewportB = pageB.getViewport({ scale: viewportA.width / widthB, rotation: (pageB.rotate + this.rotation) % 360 })
		const ratio = canvasRatio(viewportA.width, viewportA.height, window.devicePixelRatio || 1)
		const draw = async (page: PDFPageProxy, viewport: typeof viewportA): Promise<HTMLCanvasElement> => {
			const canvas = document.createElement('canvas')
			canvas.width = Math.floor(viewportA.width * ratio)
			canvas.height = Math.floor(viewportA.height * ratio)
			await page.render({ canvas, viewport, transform: [ratio, 0, 0, ratio, 0, 0] }).promise
			return canvas
		}
		try {
			const [a, b] = await Promise.all([draw(pageA, viewportA), draw(pageB, viewportB)])
			if (token !== this.compareToken) {
				return
			}
			const target = this.compareCanvas
			target.width = a.width
			target.height = a.height
			target.style.width = `${Math.floor(viewportA.width)}px`
			target.style.height = `${Math.floor(viewportA.height)}px`
			const context = target.getContext('2d')
			if (!context) {
				return
			}
			context.globalCompositeOperation = 'source-over'
			context.globalAlpha = 1
			context.fillStyle = '#fff'
			context.fillRect(0, 0, target.width, target.height)
			context.drawImage(a, 0, 0)
			if (this.compareMode === 'difference') {
				// iguais → preto; o filtro de CSS inverte, e o que mudou fica escuro sobre fundo branco
				context.globalCompositeOperation = 'difference'
			} else {
				context.globalAlpha = Number(this.opacity.value)
			}
			context.drawImage(b, 0, 0)
			target.classList.toggle('bimcde-pdf__compare-canvas--difference', this.compareMode === 'difference')
			this.root.dataset.compareMode = this.compareMode
			this.root.dataset.compareRendered = String(token)
		} catch (error) {
			if (!isCancelled(error)) {
				this.root.dataset.pdfError = error instanceof Error ? error.message : String(error)
			}
		}
	}

	// ----- imagens -----

	private async showImage(data: Uint8Array, name: string): Promise<void> {
		const extension = name.slice(name.lastIndexOf('.') + 1).toLowerCase()
		const type = extension === 'png' ? 'image/png' : 'image/jpeg'
		this.imageUrl = URL.createObjectURL(new Blob([data.slice().buffer], { type }))
		const img = h('img', { class: 'bimcde-pdf__image', attrs: { alt: name, 'data-tool': 'image' } })
		const overlay = document.createElementNS(SVG_NS, 'svg')
		overlay.setAttribute('class', 'bimcde-pdf__overlay')
		overlay.setAttribute('viewBox', '0 0 1 1')
		overlay.setAttribute('preserveAspectRatio', 'none')
		const wrap = h('div', { class: 'bimcde-pdf__page bimcde-pdf__page--image', attrs: { 'data-page': '1' } }, img)
		wrap.append(overlay)
		this.scroller.append(wrap)
		await new Promise<void>((resolve, reject) => {
			img.addEventListener('load', () => resolve(), { once: true })
			img.addEventListener('error', () => reject(new Error('image')), { once: true })
			img.src = this.imageUrl as string
		})
		this.imageSize = { width: img.naturalWidth, height: img.naturalHeight }
		this.root.dataset.pages = '1'
		this.root.dataset.imageSize = `${img.naturalWidth}x${img.naturalHeight}`
		this.fitImage()
	}

	private fitImage(): void {
		const turned = this.rotation % 180 !== 0
		const width = turned ? this.imageSize.height : this.imageSize.width
		if (width > 0) {
			this.zoom = Math.round(clampZoom((this.scroller.clientWidth - 32) / width) * 100) / 100
		}
		this.layoutImage()
	}

	private layoutImage(): void {
		const wrap = this.scroller.querySelector<HTMLElement>('.bimcde-pdf__page--image')
		const img = wrap?.querySelector('img')
		if (!wrap || !img) {
			return
		}
		const turned = this.rotation % 180 !== 0
		const width = this.imageSize.width * this.zoom
		const height = this.imageSize.height * this.zoom
		wrap.style.width = `${Math.floor(turned ? height : width)}px`
		wrap.style.height = `${Math.floor(turned ? width : height)}px`
		img.style.width = `${Math.floor(width)}px`
		img.style.height = `${Math.floor(height)}px`
		// gira em torno do centro do contêiner, que já tem as dimensões trocadas
		img.style.transform = `translate(-50%, -50%) rotate(${this.rotation}deg)`
		this.root.dataset.zoom = String(this.zoom)
		this.root.dataset.rotation = String(this.rotation)
		this.zoomLabel.textContent = `${Math.round(this.zoom * 100)}%`
	}
}
