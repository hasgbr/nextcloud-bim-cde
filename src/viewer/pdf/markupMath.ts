/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Geometria pura das marcações sobre PDF (etapa 3.5).
 *
 * As marcações vivem no espaço **normalizado e sem rotação** da página (0..1 nos dois eixos, origem
 * no canto superior esquerdo da página como ela é no arquivo). Assim sobrevivem a zoom, a girar a
 * vista e a pranchas de tamanhos diferentes. O que é mostrado na tela passa por `overlayTransform`
 * (`pdfMath.ts`); aqui estão as conversões entre os dois espaços.
 */

export type MarkupTool = 'pin' | 'rect' | 'cloud' | 'arrow' | 'text'

export const MARKUP_TOOLS: readonly MarkupTool[] = ['pin', 'rect', 'cloud', 'arrow', 'text']

export interface Point {
	x: number
	y: number
}

export interface Shape {
	type: MarkupTool
	/** pin e text: 1 ponto; rect e cloud: 2 cantos opostos; arrow: cauda e ponta. */
	points: Point[]
	text?: string
	/** `RRGGBB`. */
	color?: string
}

export interface NormRect {
	x: number
	y: number
	w: number
	h: number
}

/** Pontos exigidos por tipo (o servidor aceita até 500; a interface só desenha estes). */
export const POINTS_PER_TOOL: Record<MarkupTool, number> = { pin: 1, rect: 2, cloud: 2, arrow: 2, text: 1 }

/**
 * Ponto da tela (0..1 dentro da página girada, como aparece) → espaço normalizado sem rotação.
 * É a inversa de `overlayTransform`.
 *
 * @param u posição horizontal na página como exibida (0 a 1)
 * @param v posição vertical na página como exibida (0 a 1)
 * @param rotation rotação total exibida (múltiplo de 90)
 */
export function fromDisplayed(u: number, v: number, rotation: number): Point {
	switch (((rotation % 360) + 360) % 360) {
		case 90: return { x: v, y: 1 - u }
		case 180: return { x: 1 - u, y: 1 - v }
		case 270: return { x: 1 - v, y: u }
		default: return { x: u, y: v }
	}
}

/**
 * Ponto do espaço sem rotação → posição na página como exibida (0..1).
 *
 * @param p ponto normalizado sem rotação
 * @param rotation rotação total exibida (múltiplo de 90)
 */
export function toDisplayed(p: Point, rotation: number): Point {
	switch (((rotation % 360) + 360) % 360) {
		case 90: return { x: 1 - p.y, y: p.x }
		case 180: return { x: 1 - p.x, y: 1 - p.y }
		case 270: return { x: p.y, y: 1 - p.x }
		default: return { x: p.x, y: p.y }
	}
}

/**
 * Limita um número ao intervalo 0..1.
 *
 * @param n número
 */
export function clamp01(n: number): number {
	return Math.min(1, Math.max(0, n))
}

/**
 * Retângulo que envolve as marcações, com folga, no mínimo `min` de lado e dentro da página. É a
 * região mostrada na miniatura do apontamento.
 *
 * @param shapes marcações da página
 * @param pad folga em volta (fração da página)
 * @param min lado mínimo (fração da página), para que um pino sozinho tenha contexto
 */
export function boundsOf(shapes: Shape[], pad = 0.03, min = 0.2): NormRect {
	const xs = shapes.flatMap((s) => s.points.map((p) => p.x))
	const ys = shapes.flatMap((s) => s.points.map((p) => p.y))
	if (xs.length === 0) {
		return { x: 0, y: 0, w: 1, h: 1 }
	}
	// cada eixo ganha o lado mínimo, mantendo o centro
	const span = (values: number[]): [number, number] => {
		const lo = Math.min(...values) - pad
		const hi = Math.max(...values) + pad
		if (hi - lo >= min) {
			return [lo, hi]
		}
		const mid = (lo + hi) / 2
		return [mid - min / 2, mid + min / 2]
	}
	const [x0, x1] = span(xs)
	const [y0, y1] = span(ys)
	// desloca para dentro da página sem encolher
	const w = Math.min(1, x1 - x0)
	const h = Math.min(1, y1 - y0)
	const x = Math.min(1 - w, Math.max(0, x0))
	const y = Math.min(1 - h, Math.max(0, y0))
	return { x, y, w, h }
}

/**
 * Caminho SVG de uma "nuvem de revisão": o retângulo com as bordas em arcos. O tamanho médio de
 * cada arco é `bump` (fração da página); os cantos fecham o contorno.
 *
 * @param a um canto
 * @param b o canto oposto
 * @param bump tamanho aproximado de cada arco
 * @return o atributo `d` do `<path>`
 */
export function cloudPath(a: Point, b: Point, bump = 0.025): string {
	const x0 = Math.min(a.x, b.x)
	const x1 = Math.max(a.x, b.x)
	const y0 = Math.min(a.y, b.y)
	const y1 = Math.max(a.y, b.y)
	const arcs = (length: number): number => Math.max(2, Math.round(length / bump))
	const f = (n: number): string => (Math.round(n * 10000) / 10000).toString()
	const parts = [`M ${f(x0)} ${f(y0)}`]
	const edge = (fromX: number, fromY: number, toX: number, toY: number): void => {
		const n = arcs(Math.hypot(toX - fromX, toY - fromY))
		const r = Math.hypot(toX - fromX, toY - fromY) / n / 2
		for (let i = 1; i <= n; i++) {
			const x = fromX + ((toX - fromX) * i) / n
			const y = fromY + ((toY - fromY) * i) / n
			// sweep 1 com o contorno no sentido horário: os arcos saem para fora do retângulo
			parts.push(`A ${f(r)} ${f(r)} 0 0 1 ${f(x)} ${f(y)}`)
		}
	}
	edge(x0, y0, x1, y0)
	edge(x1, y0, x1, y1)
	edge(x1, y1, x0, y1)
	edge(x0, y1, x0, y0)
	parts.push('Z')
	return parts.join(' ')
}

/**
 * Pontas da seta: dois segmentos a partir da ponta, abertos 25° para cada lado da haste.
 *
 * @param tail ponto de partida
 * @param head ponta da seta
 * @param size comprimento de cada segmento (fração da página)
 * @param aspect largura/altura da página, para a ponta parecer igual nos dois eixos
 * @return os dois pontos das extremidades das pontas
 */
export function arrowHead(tail: Point, head: Point, size = 0.025, aspect = 1): [Point, Point] {
	// trabalha em unidades isotrópicas (x multiplicado pela razão de aspecto) e volta ao normalizado
	const dx = (tail.x - head.x) * aspect
	const dy = tail.y - head.y
	const length = Math.hypot(dx, dy) || 1
	const ux = dx / length
	const uy = dy / length
	const angle = (25 * Math.PI) / 180
	const rot = (sign: number): Point => {
		const c = Math.cos(sign * angle)
		const s = Math.sin(sign * angle)
		return { x: head.x + ((ux * c - uy * s) * size) / aspect, y: head.y + (ux * s + uy * c) * size }
	}
	return [rot(1), rot(-1)]
}

/**
 * Ao menos 1% da página entre os pontos, para não gravar retângulos e setas de tamanho zero por um clique.
 *
 * @param a ponto inicial
 * @param b ponto final
 */
export function isDrag(a: Point, b: Point): boolean {
	return Math.hypot(a.x - b.x, a.y - b.y) >= 0.01
}
