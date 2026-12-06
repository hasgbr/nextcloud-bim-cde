/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { Box3, Vector3 } from 'three'
import { describe, expect, it } from 'vitest'
import { placeCamera, VIEW_PRESETS } from './viewPresets.ts'

const box = new Box3(new Vector3(0, 0, 0), new Vector3(10, 6, 4))

describe('placeCamera', () => {
	it('sempre olha para o centro da caixa', () => {
		for (const preset of VIEW_PRESETS) {
			expect(placeCamera(box, preset).target.toArray()).toEqual([5, 3, 2])
		}
	})

	it('cada vista fica do lado certo do modelo (mundo Y para cima)', () => {
		const side = (preset: Parameters<typeof placeCamera>[1]) => placeCamera(box, preset).position.clone().sub(new Vector3(5, 3, 2))
		expect(side('top').y).toBeGreaterThan(0)
		expect(side('bottom').y).toBeLessThan(0)
		expect(side('front').z).toBeGreaterThan(0)
		expect(side('back').z).toBeLessThan(0)
		expect(side('right').x).toBeGreaterThan(0)
		expect(side('left').x).toBeLessThan(0)
		const iso = side('iso')
		expect(iso.x).toBeGreaterThan(0)
		expect(iso.y).toBeGreaterThan(0)
		expect(iso.z).toBeGreaterThan(0)
	})

	it('a câmera fica fora da esfera que envolve o modelo', () => {
		const radius = box.getSize(new Vector3()).length() / 2
		for (const preset of VIEW_PRESETS) {
			const { position, target } = placeCamera(box, preset)
			expect(position.distanceTo(target)).toBeGreaterThan(radius)
		}
	})

	it('caixa vazia ou minúscula não gera distância zero', () => {
		const { position, target } = placeCamera(new Box3(new Vector3(), new Vector3()), 'front')
		expect(position.distanceTo(target)).toBeGreaterThan(0)
	})
})
