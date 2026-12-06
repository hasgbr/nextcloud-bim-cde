/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { shapeElement } from './markupSvg.ts'

describe('shapeElement', () => {
	it('cada tipo gera o elemento esperado', () => {
		const a = { x: 0.1, y: 0.1 }
		const b = { x: 0.4, y: 0.3 }
		expect(shapeElement({ type: 'pin', points: [a] }, 0.7)?.tagName).toBe('g')
		expect(shapeElement({ type: 'rect', points: [a, b] }, 0.7)?.tagName).toBe('rect')
		expect(shapeElement({ type: 'cloud', points: [a, b] }, 0.7)?.tagName).toBe('path')
		expect(shapeElement({ type: 'arrow', points: [a, b] }, 0.7)?.tagName).toBe('path')
		expect(shapeElement({ type: 'text', points: [a], text: 'Ver detalhe' }, 0.7)?.tagName).toBe('g')
	})

	it('o retângulo aceita os cantos em qualquer ordem', () => {
		const r = shapeElement({ type: 'rect', points: [{ x: 0.5, y: 0.6 }, { x: 0.2, y: 0.1 }] }, 1)!
		expect(r.getAttribute('x')).toBe('0.2')
		expect(r.getAttribute('y')).toBe('0.1')
		expect(r.getAttribute('width')).toBe('0.3')
		expect(r.getAttribute('height')).toBe('0.5')
	})

	it('falta de pontos ou de texto não gera elemento', () => {
		expect(shapeElement({ type: 'rect', points: [{ x: 0, y: 0 }] }, 1)).toBeNull()
		expect(shapeElement({ type: 'pin', points: [] }, 1)).toBeNull()
		expect(shapeElement({ type: 'text', points: [{ x: 0, y: 0 }] }, 1)).toBeNull()
	})

	it('o texto vira nó de texto, nunca marcação', () => {
		const g = shapeElement({ type: 'text', points: [{ x: 0.1, y: 0.1 }], text: '<img src=x onerror=alert(1)>' }, 1)!
		expect(g.querySelector('img')).toBeNull()
		expect(g.querySelector('text')?.textContent).toBe('<img src=x onerror=alert(1)>')
	})

	it('a cor da marcação é aplicada', () => {
		const r = shapeElement({ type: 'rect', points: [{ x: 0, y: 0 }, { x: 0.1, y: 0.1 }], color: '00AA00' }, 1)!
		expect(r.getAttribute('stroke')).toBe('#00AA00')
	})
})
