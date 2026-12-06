/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { WorldCamera } from './bcfSpace.ts'

import { Matrix4, Plane, Vector3 } from 'three'
import { describe, expect, it } from 'vitest'
import { cameraFromBcf, cameraToBcf, clippingPlaneFromBcf, clippingPlaneToBcf, directionFromBcf, directionToBcf, parseBcfColor, pointFromBcf, pointToBcf, toBcfColor } from './bcfSpace.ts'

const EPS = 1e-6

/**
 * @param a primeiro vetor
 * @param b segundo vetor
 */
function close(a: Vector3, b: Vector3): void {
	expect(a.distanceTo(b)).toBeLessThan(EPS)
}

// modelo deslocado da origem: translação e uma rotação em torno do eixo vertical
const SHIFTED = new Matrix4().makeRotationY(0.6).setPosition(1234.5, -20, 987.25)

describe('conversão de eixos', () => {
	it('X da BCF fica em X; Z da BCF (para cima) fica em Y (para cima do three)', () => {
		close(pointFromBcf({ x: 1, y: 0, z: 0 }), new Vector3(1, 0, 0))
		close(pointFromBcf({ x: 0, y: 0, z: 1 }), new Vector3(0, 1, 0))
		// Y da BCF (norte) vira -Z do three
		close(pointFromBcf({ x: 0, y: 1, z: 0 }), new Vector3(0, 0, -1))
	})

	it.each([new Matrix4(), SHIFTED])('ponto e direção fazem ida e volta', (base) => {
		const p = new Vector3(12.5, -3.25, 40)
		close(pointFromBcf(pointToBcf(p, base), base), p)
		const d = new Vector3(0.3, -0.5, 0.8).normalize()
		close(directionFromBcf(directionToBcf(d, base), base), d)
	})

	it('direção ignora a translação da matriz base', () => {
		const d = new Vector3(0, 0, -1)
		const withShift = directionToBcf(d, new Matrix4().makeTranslation(500, 500, 500))
		const without = directionToBcf(d)
		expect(withShift).toEqual(without)
	})
})

describe('câmera', () => {
	const persp: WorldCamera = {
		position: new Vector3(1250, 18, 1010),
		direction: new Vector3(-0.4, -0.2, -0.9).normalize(),
		up: new Vector3(0, 1, 0),
		projection: 'perspective',
		fov: 55,
		viewHeight: 0,
	}
	// up inclinado (câmera "rolada"): a That Open perderia isto
	const tilted: WorldCamera = { ...persp, up: new Vector3(0.3, 0.9, 0.1) }

	it.each([
		['perspectiva, mundo na origem', persp, new Matrix4()],
		['perspectiva, modelo deslocado', persp, SHIFTED],
		['up inclinado, modelo deslocado', tilted, SHIFTED],
	])('%s: toBcf(fromBcf(x)) volta ao mesmo estado', (_name, cam, base) => {
		const back = cameraFromBcf(cameraToBcf(cam, base), base)!
		close(back.position, cam.position)
		close(back.direction, cam.direction)
		// o up é ortogonalizado: compara com a mesma ortogonalização do original
		const expectedUp = cam.up.clone().addScaledVector(cam.direction, -cam.up.dot(cam.direction)).normalize()
		close(back.up, expectedUp)
		expect(back.projection).toBe('perspective')
		expect(back.fov).toBeCloseTo(55, 9)
	})

	it('ortográfica guarda a escala (altura da janela)', () => {
		const ortho: WorldCamera = { ...persp, projection: 'orthographic', viewHeight: 24.5 }
		const bcf = cameraToBcf(ortho, SHIFTED)
		expect('orthogonal_camera' in bcf).toBe(true)
		const back = cameraFromBcf(bcf, SHIFTED)!
		expect(back.projection).toBe('orthographic')
		expect(back.viewHeight).toBeCloseTo(24.5, 9)
	})

	it('o ponto de vista fica nas coordenadas do IFC, não nas do three', () => {
		const cam: WorldCamera = { ...persp, position: new Vector3(10, 3, -20), direction: new Vector3(0, 0, -1), up: new Vector3(0, 1, 0) }
		const bcf = cameraToBcf(cam) as { perspective_camera: { camera_view_point: { x: number, y: number, z: number }, camera_direction: { y: number }, camera_up_vector: { z: number } } }
		expect(bcf.perspective_camera.camera_view_point).toEqual({ x: 10, y: 20, z: 3 })
		// olhar para -Z do three é olhar para +Y (norte) da BCF; o up do three é +Z da BCF
		expect(bcf.perspective_camera.camera_direction.y).toBeCloseTo(1, 9)
		expect(bcf.perspective_camera.camera_up_vector.z).toBeCloseTo(1, 9)
	})

	it('up nulo (como a That Open importa) ou paralelo à direção cai num eixo válido', () => {
		const base = { camera_view_point: { x: 0, y: 0, z: 0 }, camera_direction: { x: 0, y: 1, z: 0 }, field_of_view: 60 }
		for (const up of [{ x: 0, y: 0, z: 0 }, { x: 0, y: 2, z: 0 }]) {
			const cam = cameraFromBcf({ perspective_camera: { ...base, camera_up_vector: up } })!
			expect(cam.up.length()).toBeCloseTo(1, 9)
			expect(Math.abs(cam.up.dot(cam.direction))).toBeLessThan(EPS)
		}
		// olhando para cima (direção = +Z da BCF), o fallback ainda é um vetor ortogonal
		const vertical = cameraFromBcf({ perspective_camera: { ...base, camera_direction: { x: 0, y: 0, z: 1 }, camera_up_vector: { x: 0, y: 0, z: 0 } } })!
		expect(Math.abs(vertical.up.dot(vertical.direction))).toBeLessThan(EPS)
	})

	it('direção nula é rejeitada', () => {
		expect(cameraFromBcf({ perspective_camera: { camera_view_point: { x: 0, y: 0, z: 0 }, camera_direction: { x: 0, y: 0, z: 0 }, camera_up_vector: { x: 0, y: 0, z: 1 }, field_of_view: 60 } })).toBeNull()
		expect(cameraFromBcf({})).toBeNull()
	})
})

describe('plano de corte', () => {
	it.each([new Matrix4(), SHIFTED])('ida e volta preserva o lado mantido', (base) => {
		const plane = new Plane(new Vector3(0, -1, 0), 6.5) // mantém y <= 6.5
		const back = clippingPlaneFromBcf(clippingPlaneToBcf(plane, base), base)!
		expect(back.normal.distanceTo(plane.normal)).toBeLessThan(EPS)
		expect(Math.abs(back.constant - plane.constant)).toBeLessThan(1e-6)
	})

	it('direction aponta para o lado removido', () => {
		const keepBelow = new Plane(new Vector3(0, -1, 0), 6.5)
		const bcf = clippingPlaneToBcf(keepBelow)
		// o três mantém y <= 6.5, remove o que está acima: na BCF isso é +Z
		expect(bcf.direction.z).toBeCloseTo(1, 9)
		expect(bcf.location.z).toBeCloseTo(6.5, 9)
	})

	it('direção nula é rejeitada', () => {
		expect(clippingPlaneFromBcf({ location: { x: 0, y: 0, z: 0 }, direction: { x: 0, y: 0, z: 0 } })).toBeNull()
	})
})

describe('cores', () => {
	it('lê RRGGBB e AARRGGBB', () => {
		expect(parseBcfColor('FF0000')).toEqual({ hex: '#ff0000', opacity: 1 })
		expect(parseBcfColor('80FF0000')?.hex).toBe('#ff0000')
		expect(parseBcfColor('80FF0000')?.opacity).toBeCloseTo(0.502, 3)
		expect(parseBcfColor('xyz')).toBeNull()
	})

	it('grava em maiúsculas, sem #', () => {
		expect(toBcfColor('#ffb703')).toBe('FFB703')
	})
})
