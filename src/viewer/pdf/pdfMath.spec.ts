/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { canvasRatio, clampZoom, fitWidthZoom, foldText, MAX_CANVAS_PIXELS, MAX_ZOOM, MIN_ZOOM, movePage, normalizeRotation, overlayTransform, searchPages, stepZoom } from './pdfMath.ts'

describe('zoom', () => {
	it('limita ao intervalo e ignora valores inválidos', () => {
		expect(clampZoom(0.01)).toBe(MIN_ZOOM)
		expect(clampZoom(99)).toBe(MAX_ZOOM)
		expect(clampZoom(Number.NaN)).toBe(1)
		expect(clampZoom(1.5)).toBe(1.5)
	})
	it('aproxima e afasta em passos e para nos limites', () => {
		expect(stepZoom(1, 1)).toBe(1.25)
		expect(stepZoom(1, -1)).toBe(0.8)
		expect(stepZoom(MAX_ZOOM, 1)).toBe(MAX_ZOOM)
		expect(stepZoom(MIN_ZOOM, -1)).toBe(MIN_ZOOM)
	})
	it('encaixa na largura considerando a rotação', () => {
		expect(fitWidthZoom(800, 400, 600, 0)).toBe(2)
		expect(fitWidthZoom(800, 400, 600, 90)).toBeCloseTo(800 / 600)
		expect(fitWidthZoom(800, 0, 0, 0)).toBe(1)
	})
})

describe('normalizeRotation', () => {
	it('mantém múltiplos de 90 entre 0 e 270', () => {
		expect(normalizeRotation(0)).toBe(0)
		expect(normalizeRotation(90)).toBe(90)
		expect(normalizeRotation(360)).toBe(0)
		expect(normalizeRotation(-90)).toBe(270)
		expect(normalizeRotation(450)).toBe(90)
	})
})

describe('busca', () => {
	it('ignora caixa e acentos', () => {
		expect(foldText('PLANTA Baixa – Pavimento Térreo')).toBe('planta baixa – pavimento terreo')
	})
	it('conta ocorrências por página', () => {
		const pages = ['Planta baixa. PLANTA do térreo', 'Corte AA', 'sem nada']
		expect(searchPages(pages, 'planta')).toEqual([{ page: 1, count: 2 }])
		expect(searchPages(pages, 'terreo')).toEqual([{ page: 1, count: 1 }])
		expect(searchPages(pages, 'corte')).toEqual([{ page: 2, count: 1 }])
		expect(searchPages(pages, '   ')).toEqual([])
		expect(searchPages(pages, 'inexistente')).toEqual([])
	})
})

describe('movePage', () => {
	it('não sai do documento', () => {
		expect(movePage(1, -1, 3)).toBe(1)
		expect(movePage(3, 1, 3)).toBe(3)
		expect(movePage(2, 1, 3)).toBe(3)
		expect(movePage(1, 5, 0)).toBe(1)
	})
})

describe('canvasRatio', () => {
	it('mantém o devicePixelRatio em páginas normais', () => {
		expect(canvasRatio(800, 1100, 2)).toBe(2)
		expect(canvasRatio(800, 1100, 0)).toBe(1)
	})
	it('reduz a resolução quando a página passaria do limite', () => {
		const ratio = canvasRatio(10000, 8000, 2)
		expect(ratio).toBeLessThan(2)
		expect(10000 * 8000 * ratio * ratio).toBeCloseTo(MAX_CANVAS_PIXELS, -3)
	})
})

describe('overlayTransform', () => {
	it('gira o espaço 0..1 junto com a página', () => {
		expect(overlayTransform(0)).toBe('')
		expect(overlayTransform(90)).toBe('translate(1 0) rotate(90)')
		expect(overlayTransform(180)).toBe('translate(1 1) rotate(180)')
		expect(overlayTransform(-90)).toBe('translate(0 1) rotate(270)')
		expect(overlayTransform(360)).toBe('')
	})
})
