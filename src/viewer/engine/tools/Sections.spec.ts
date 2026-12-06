/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { EngineContext } from './context.ts'

import { Plane, Vector3 } from 'three'
import { describe, expect, it, vi } from 'vitest'
import { sectionFromPlane, Sections, setPlane } from './Sections.ts'

describe('setPlane', () => {
	it('mantém o lado de baixo por padrão', () => {
		const plane = new Plane()
		setPlane(plane, 'y', 3, false)
		expect(plane.distanceToPoint(new Vector3(0, 2, 0))).toBeGreaterThan(0) // mantido
		expect(plane.distanceToPoint(new Vector3(0, 4, 0))).toBeLessThan(0) // cortado
	})
	it('inverte para manter o lado de cima', () => {
		const plane = new Plane()
		setPlane(plane, 'y', 3, true)
		expect(plane.distanceToPoint(new Vector3(0, 4, 0))).toBeGreaterThan(0)
		expect(plane.distanceToPoint(new Vector3(0, 2, 0))).toBeLessThan(0)
	})
	it('funciona nos outros eixos', () => {
		const plane = new Plane()
		setPlane(plane, 'x', -1, false)
		expect(plane.distanceToPoint(new Vector3(-2, 0, 0))).toBeGreaterThan(0)
		setPlane(plane, 'z', 5, true)
		expect(plane.distanceToPoint(new Vector3(0, 0, 6))).toBeGreaterThan(0)
	})
})

describe('Sections', () => {
	const makeCtx = (): { ctx: EngineContext, renderer: { clippingPlanes: Plane[] }, model: { useClippingPlanes: ReturnType<typeof vi.fn> } } => {
		const renderer = { clippingPlanes: [] as Plane[] }
		const model = { useClippingPlanes: vi.fn() }
		const ctx = {
			renderer: () => renderer,
			models: () => new Map([['1', model]]),
			refresh: vi.fn(),
		} as unknown as EngineContext
		return { ctx, renderer, model }
	}

	it('compartilha o mesmo array com o renderizador e conta os cortes', () => {
		const { ctx, renderer, model } = makeCtx()
		const sections = new Sections(ctx)
		expect(renderer.clippingPlanes).toBe(sections.planes)
		const a = sections.add('y', 2)
		sections.add('x', 0)
		expect(sections.count).toBe(2)
		expect(renderer.clippingPlanes).toHaveLength(2)
		expect(model.useClippingPlanes).toHaveBeenLastCalledWith(sections.planes)
		sections.update(a.id, { position: 5, flip: true })
		expect(a.plane.constant).toBe(-5)
		sections.remove(a.id)
		expect(sections.count).toBe(1)
		expect(renderer.clippingPlanes).toBe(sections.planes)
		sections.clear()
		expect(sections.count).toBe(0)
		expect(sections.planes).toHaveLength(0)
	})
})

describe('sectionFromPlane', () => {
	it.each([
		['x', 2.5, false],
		['y', -4, true],
		['z', 0, false],
		['y', 7.25, true],
	] as const)('desfaz setPlane (%s, %s, flip=%s)', (axis, position, flip) => {
		const plane = new Plane()
		setPlane(plane, axis, position, flip)
		expect(sectionFromPlane(plane)).toEqual({ axis, position, flip })
	})

	it('plano inclinado não tem representação', () => {
		expect(sectionFromPlane(new Plane(new Vector3(1, 1, 0).normalize(), 2))).toBeNull()
	})
})
