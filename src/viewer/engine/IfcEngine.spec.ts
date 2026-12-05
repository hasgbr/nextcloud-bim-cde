/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { IfcEngine } from './IfcEngine.ts'

describe('IfcEngine', () => {
	it('aponta o worker e o WASM para a pasta do próprio app (nunca CDN)', () => {
		const engine = new IfcEngine({ assetBase: '/custom_apps/bimcde/js/vendor' })
		expect(engine.workerUrl).toBe('/custom_apps/bimcde/js/vendor/fragments-worker.mjs')
		expect(engine.wasmPath).toBe('/custom_apps/bimcde/js/vendor/web-ifc/')
		expect(engine.workerUrl).not.toMatch(/^https?:/)
	})

	it('dispose é idempotente mesmo sem init', () => {
		const engine = new IfcEngine({ assetBase: '/x' })
		engine.dispose()
		expect(() => engine.dispose()).not.toThrow()
	})
})
