/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Desenho das marcações em SVG (etapa 3.5). Só atributos de apresentação, nenhum CSS externo: o
 * mesmo SVG é serializado para virar a imagem do ponto de vista. O texto da marcação entra sempre
 * como `textContent`.
 *
 * O viewBox da página é 0..1 nos dois eixos e esticado ao tamanho da página, então círculos e
 * texto precisam ser corrigidos pela razão de aspecto (`aspect` = largura/altura da página sem
 * rotação) para não saírem achatados.
 */
import type { Point, Shape } from './markupMath.ts'

import { arrowHead, cloudPath } from './markupMath.ts'

const NS = 'http://www.w3.org/2000/svg'

/** Cor padrão das marcações (vermelho revisão). */
export const DEFAULT_COLOR = 'E5231B'

/** Espessura do traço, em px de tela (não escala com o zoom). */
const STROKE = 3

/** Raio do pino e altura do texto, como fração da altura da página. */
const PIN_RADIUS = 0.012
const TEXT_SIZE = 0.016

/**
 *
 * @param name
 * @param attrs
 */
function el<K extends keyof SVGElementTagNameMap>(name: K, attrs: Record<string, string>): SVGElementTagNameMap[K] {
	const node = document.createElementNS(NS, name)
	for (const [key, value] of Object.entries(attrs)) {
		node.setAttribute(key, value)
	}
	return node
}

/**
 * Elemento SVG de uma marcação.
 *
 * @param shape marcação
 * @param aspect largura/altura da página sem rotação
 * @return o elemento, ou null se a marcação não tem os pontos que o tipo exige
 */
export function shapeElement(shape: Shape, aspect: number): SVGElement | null {
	const color = `#${shape.color ?? DEFAULT_COLOR}`
	const line = { stroke: color, 'stroke-width': String(STROKE), 'vector-effect': 'non-scaling-stroke', fill: 'none', 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }
	const [a, b] = shape.points as [Point | undefined, Point | undefined]
	const f = (n: number): string => String(Math.round(n * 100000) / 100000)
	switch (shape.type) {
		case 'pin': {
			if (!a) {
				return null
			}
			// gota: círculo com um ponto central, centrado no ponto marcado
			const g = el('g', { transform: `translate(${f(a.x)} ${f(a.y)}) scale(${f(1 / aspect)} 1)` })
			g.append(
				el('circle', { r: String(PIN_RADIUS), fill: color, 'fill-opacity': '0.25', stroke: color, 'stroke-width': String(STROKE), 'vector-effect': 'non-scaling-stroke' }),
				el('circle', { r: String(PIN_RADIUS / 4), fill: color }),
			)
			return g
		}
		case 'rect': {
			if (!a || !b) {
				return null
			}
			return el('rect', { ...line, x: f(Math.min(a.x, b.x)), y: f(Math.min(a.y, b.y)), width: f(Math.abs(a.x - b.x)), height: f(Math.abs(a.y - b.y)) })
		}
		case 'cloud': {
			if (!a || !b) {
				return null
			}
			return el('path', { ...line, d: cloudPath(a, b, 0.02) })
		}
		case 'arrow': {
			if (!a || !b) {
				return null
			}
			const [left, right] = arrowHead(a, b, 0.025, aspect)
			return el('path', { ...line, d: `M ${f(a.x)} ${f(a.y)} L ${f(b.x)} ${f(b.y)} M ${f(left.x)} ${f(left.y)} L ${f(b.x)} ${f(b.y)} L ${f(right.x)} ${f(right.y)}` })
		}
		case 'text': {
			if (!a || !shape.text) {
				return null
			}
			const text = el('text', { x: '0', y: '0', fill: color, 'font-size': String(TEXT_SIZE), 'font-family': 'sans-serif', 'font-weight': 'bold', 'dominant-baseline': 'hanging' })
			text.textContent = shape.text
			const g = el('g', { transform: `translate(${f(a.x)} ${f(a.y)}) scale(${f(1 / aspect)} 1)` })
			g.append(text)
			return g
		}
	}
}
