/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Contas das medições (módulo puro: só vetores simples, sem three, para testar com vitest).
 */

export interface Point3 {
	x: number
	y: number
	z: number
}

/**
 * Distância entre dois pontos.
 *
 * @param a primeiro ponto
 * @param b segundo ponto
 * @return distância euclidiana (mesma unidade do modelo, em geral metros)
 */
export function distance(a: Point3, b: Point3): number {
	return Math.hypot(b.x - a.x, b.y - a.y, b.z - a.z)
}

/**
 * Soma dos trechos de uma poligonal aberta.
 *
 * @param points vértices em ordem
 * @return comprimento total (0 com menos de 2 pontos)
 */
export function pathLength(points: Point3[]): number {
	let total = 0
	for (let i = 1; i < points.length; i++) {
		total += distance(points[i - 1], points[i])
	}
	return total
}

/**
 * Área de um polígono plano no espaço (soma dos produtos vetoriais, método de Newell).
 * Vale para qualquer orientação do plano; pontos fora do plano dão a área da projeção média.
 *
 * @param points vértices em ordem (horária ou anti-horária)
 * @return área (0 com menos de 3 pontos)
 */
export function polygonArea(points: Point3[]): number {
	if (points.length < 3) {
		return 0
	}
	let nx = 0
	let ny = 0
	let nz = 0
	for (let i = 0; i < points.length; i++) {
		const p = points[i]
		const q = points[(i + 1) % points.length]
		nx += (p.y - q.y) * (p.z + q.z)
		ny += (p.z - q.z) * (p.x + q.x)
		nz += (p.x - q.x) * (p.y + q.y)
	}
	return Math.hypot(nx, ny, nz) / 2
}
