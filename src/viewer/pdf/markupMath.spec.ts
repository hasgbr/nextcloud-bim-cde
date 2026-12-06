/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { arrowHead, boundsOf, cloudPath, fromDisplayed, isDrag, toDisplayed } from './markupMath.ts'
import { overlayTransform } from './pdfMath.ts'

describe('fromDisplayed / toDisplayed', () => {
	it.each([0, 90, 180, 270])('ida e volta com rotação %s°', (rotation) => {
		for (const p of [{ x: 0.1, y: 0.7 }, { x: 0.9, y: 0.2 }, { x: 0, y: 0 }, { x: 1, y: 1 }]) {
			const shown = toDisplayed(p, rotation)
			const back = fromDisplayed(shown.x, shown.y, rotation)
			expect(back.x).toBeCloseTo(p.x, 12)
			expect(back.y).toBeCloseTo(p.y, 12)
		}
	})

	it.each([90, 180, 270])('concorda com o transform SVG da camada (%s°)', (rotation) => {
		// aplica a transformação do SVG ao ponto, à mão: translate(tx ty) rotate(a)
		const match = /translate\(([\d.]+) ([\d.]+)\) rotate\((\d+)\)/.exec(overlayTransform(rotation))!
		const [tx, ty, deg] = [Number(match[1]), Number(match[2]), Number(match[3])]
		const rad = (deg * Math.PI) / 180
		const p = { x: 0.3, y: 0.8 }
		const svg = { x: tx + p.x * Math.cos(rad) - p.y * Math.sin(rad), y: ty + p.x * Math.sin(rad) + p.y * Math.cos(rad) }
		const shown = toDisplayed(p, rotation)
		expect(shown.x).toBeCloseTo(svg.x, 12)
		expect(shown.y).toBeCloseTo(svg.y, 12)
	})

	it('rotação 0 é a identidade e 360 também', () => {
		expect(fromDisplayed(0.25, 0.5, 0)).toEqual({ x: 0.25, y: 0.5 })
		expect(fromDisplayed(0.25, 0.5, 360)).toEqual({ x: 0.25, y: 0.5 })
		expect(fromDisplayed(0.25, 0.5, -90)).toEqual(fromDisplayed(0.25, 0.5, 270))
	})
})

describe('boundsOf', () => {
	it('envolve os pontos com folga', () => {
		const r = boundsOf([{ type: 'rect', points: [{ x: 0.2, y: 0.2 }, { x: 0.6, y: 0.5 }] }])
		expect(r.x).toBeCloseTo(0.17, 9)
		expect(r.y).toBeCloseTo(0.17, 9)
		expect(r.w).toBeCloseTo(0.46, 9)
		expect(r.h).toBeCloseTo(0.36, 9)
	})

	it('um pino sozinho ganha um lado mínimo', () => {
		const r = boundsOf([{ type: 'pin', points: [{ x: 0.5, y: 0.5 }] }])
		expect(r.w).toBeCloseTo(0.2, 9)
		expect(r.h).toBeCloseTo(0.2, 9)
		expect(r.x).toBeCloseTo(0.4, 9)
	})

	it('perto da borda a região é deslocada para dentro, sem encolher nem sair da página', () => {
		const r = boundsOf([{ type: 'pin', points: [{ x: 0.99, y: 0.01 }] }])
		expect(r.w).toBeCloseTo(0.2, 9)
		expect(r.x + r.w).toBeLessThanOrEqual(1 + 1e-12)
		expect(r.y).toBeGreaterThanOrEqual(0)
	})

	it('sem marcações é a página inteira', () => {
		expect(boundsOf([])).toEqual({ x: 0, y: 0, w: 1, h: 1 })
	})

	it('marcação que cobre a página toda continua dentro de 0..1', () => {
		const r = boundsOf([{ type: 'rect', points: [{ x: 0, y: 0 }, { x: 1, y: 1 }] }])
		expect(r).toEqual({ x: 0, y: 0, w: 1, h: 1 })
	})
})

describe('cloudPath', () => {
	it('fecha o contorno e tem ao menos 2 arcos por lado', () => {
		const d = cloudPath({ x: 0.1, y: 0.1 }, { x: 0.12, y: 0.12 })
		expect(d.startsWith('M 0.1 0.1')).toBe(true)
		expect(d.endsWith('Z')).toBe(true)
		expect((d.match(/A /g) ?? []).length).toBe(8)
	})

	it('aceita os cantos em qualquer ordem', () => {
		expect(cloudPath({ x: 0.6, y: 0.5 }, { x: 0.2, y: 0.2 })).toBe(cloudPath({ x: 0.2, y: 0.2 }, { x: 0.6, y: 0.5 }))
	})

	it('lados maiores têm mais arcos', () => {
		const small = (cloudPath({ x: 0, y: 0 }, { x: 0.1, y: 0.1 }).match(/A /g) ?? []).length
		const big = (cloudPath({ x: 0, y: 0 }, { x: 0.8, y: 0.8 }).match(/A /g) ?? []).length
		expect(big).toBeGreaterThan(small)
	})
})

describe('arrowHead', () => {
	it('as pontas ficam a `size` da ponta da seta, atrás dela', () => {
		const head = { x: 0.5, y: 0.5 }
		const [a, b] = arrowHead({ x: 0.2, y: 0.5 }, head, 0.03, 1)
		for (const p of [a, b]) {
			expect(Math.hypot(p.x - head.x, p.y - head.y)).toBeCloseTo(0.03, 9)
			expect(p.x).toBeLessThan(head.x)
		}
		// simétricas em relação à haste
		expect(a.y - head.y).toBeCloseTo(-(b.y - head.y), 9)
	})

	it('com razão de aspecto, o comprimento é o mesmo em pixels', () => {
		const aspect = 0.7
		const head = { x: 0.5, y: 0.5 }
		const [a] = arrowHead({ x: 0.2, y: 0.6 }, head, 0.03, aspect)
		expect(Math.hypot((a.x - head.x) * aspect, a.y - head.y)).toBeCloseTo(0.03, 9)
	})

	it('cauda e ponta no mesmo lugar não geram NaN', () => {
		const [a, b] = arrowHead({ x: 0.3, y: 0.3 }, { x: 0.3, y: 0.3 })
		expect(Number.isFinite(a.x + a.y + b.x + b.y)).toBe(true)
	})
})

describe('isDrag', () => {
	it('um clique parado não é arrasto', () => {
		expect(isDrag({ x: 0.5, y: 0.5 }, { x: 0.5, y: 0.505 })).toBe(false)
		expect(isDrag({ x: 0.5, y: 0.5 }, { x: 0.6, y: 0.5 })).toBe(true)
	})
})
