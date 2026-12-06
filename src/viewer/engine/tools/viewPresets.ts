/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Vistas predefinidas da câmera.
 *
 * O mundo do three.js é Y-para-cima: o IFC (Z para cima) chega com Z→Y e Y→-Z. Logo "frente"
 * (olhando o edifício pelo sul) é a câmera em +Z olhando para -Z, e "topo" é a câmera em +Y.
 */
import type { Box3 } from 'three'

import { Vector3 } from 'three'

export type ViewPreset = 'top' | 'bottom' | 'front' | 'back' | 'left' | 'right' | 'iso'

export const VIEW_PRESETS: readonly ViewPreset[] = ['top', 'bottom', 'front', 'back', 'left', 'right', 'iso']

/** Direção do alvo para a câmera, de cada vista (vetores unitários, exceto a isométrica). */
const DIRECTIONS: Record<ViewPreset, [number, number, number]> = {
	// o desvio mínimo em Z evita que a visada fique paralela ao eixo "para cima" no topo e na base
	top: [0, 1, 0.0001],
	bottom: [0, -1, 0.0001],
	front: [0, 0, 1],
	back: [0, 0, -1],
	left: [-1, 0, 0],
	right: [1, 0, 0],
	iso: [1, 0.8, 1],
}

/**
 * Posição e alvo da câmera para ver a caixa por uma das vistas predefinidas.
 *
 * @param box caixa que envolve o que deve aparecer
 * @param preset vista desejada
 * @param fovDegrees campo de visão vertical da câmera em perspectiva
 * @return posição da câmera e ponto para onde ela olha
 */
export function placeCamera(box: Box3, preset: ViewPreset, fovDegrees = 60): { position: Vector3, target: Vector3 } {
	const target = box.getCenter(new Vector3())
	const size = box.getSize(new Vector3())
	const radius = Math.max(size.length() / 2, 1)
	// distância para a esfera que envolve a caixa caber no campo de visão, com folga
	const distance = (radius / Math.sin((fovDegrees * Math.PI / 180) / 2)) * 1.1
	const direction = new Vector3(...DIRECTIONS[preset]).normalize()
	return { position: target.clone().addScaledVector(direction, distance), target }
}
