/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { distance, pathLength, polygonArea } from './measureMath.ts'

describe('distance', () => {
	it('mede a diagonal 3-4-5', () => {
		expect(distance({ x: 0, y: 0, z: 0 }, { x: 3, y: 4, z: 0 })).toBe(5)
	})
})

describe('pathLength', () => {
	it('soma os trechos', () => {
		expect(pathLength([{ x: 0, y: 0, z: 0 }, { x: 1, y: 0, z: 0 }, { x: 1, y: 2, z: 0 }])).toBe(3)
		expect(pathLength([{ x: 0, y: 0, z: 0 }])).toBe(0)
	})
})

describe('polygonArea', () => {
	it('área de um quadrado de 2 m, em qualquer plano', () => {
		const flat = [{ x: 0, y: 0, z: 0 }, { x: 2, y: 0, z: 0 }, { x: 2, y: 0, z: 2 }, { x: 0, y: 0, z: 2 }]
		expect(polygonArea(flat)).toBeCloseTo(4)
		expect(polygonArea([...flat].reverse())).toBeCloseTo(4)
		const wall = [{ x: 0, y: 0, z: 0 }, { x: 2, y: 0, z: 0 }, { x: 2, y: 2, z: 0 }, { x: 0, y: 2, z: 0 }]
		expect(polygonArea(wall)).toBeCloseTo(4)
	})
	it('triângulo inclinado', () => {
		expect(polygonArea([{ x: 0, y: 0, z: 0 }, { x: 4, y: 0, z: 0 }, { x: 0, y: 3, z: 3 }])).toBeCloseTo(4 * Math.hypot(3, 3) / 2)
	})
	it('menos de 3 pontos não tem área', () => {
		expect(polygonArea([{ x: 0, y: 0, z: 0 }, { x: 1, y: 1, z: 1 }])).toBe(0)
	})
})
