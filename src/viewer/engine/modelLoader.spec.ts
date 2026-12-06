/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { FileApi } from '../services/fileApi.ts'
import type { LoadProgress, ModelOps } from './modelLoader.ts'

import { describe, expect, it, vi } from 'vitest'
import { loadModel } from './modelLoader.ts'

const FRAG = new ArrayBuffer(8)

function setup(overrides: Partial<FileApi> = {}, opsOverrides: Partial<ModelOps> = {}) {
	const api: FileApi = {
		fetchContent: vi.fn().mockResolvedValue({ data: new Uint8Array([1, 2, 3]), etag: 'etag12345678' }),
		fetchFragments: vi.fn().mockResolvedValue(null),
		uploadFragments: vi.fn().mockResolvedValue(true),
		...overrides,
	}
	const ops: ModelOps = {
		loadFragments: vi.fn().mockResolvedValue(undefined),
		convertIfc: vi.fn().mockResolvedValue({ exportFragments: vi.fn().mockResolvedValue(FRAG) }),
		...opsOverrides,
	}
	return { api, ops }
}

describe('loadModel', () => {
	it('acerto no cache: não baixa nem converte o IFC', async () => {
		const { api, ops } = setup({ fetchFragments: vi.fn().mockResolvedValue({ data: FRAG, etag: 'e', source: 'shared' }) })
		const result = await loadModel(7, ops, api)
		expect(result).toMatchObject({ source: 'cache', cacheSource: 'shared', cacheRejected: false })
		expect(ops.loadFragments).toHaveBeenCalledWith(FRAG, '7', expect.any(Function))
		expect(api.fetchContent).not.toHaveBeenCalled()
		expect(ops.convertIfc).not.toHaveBeenCalled()
		expect(await result.saving).toBe(false)
	})

	it('sem cache: baixa, converte e envia os fragments em segundo plano', async () => {
		const { api, ops } = setup()
		const stages: LoadProgress['stage'][] = []
		const result = await loadModel(7, ops, api, { onProgress: (p) => stages.push(p.stage) })
		expect(result).toMatchObject({ source: 'ifc', cacheRejected: false })
		expect(ops.convertIfc).toHaveBeenCalledWith(new Uint8Array([1, 2, 3]), '7')
		// o modelo já está disponível; o envio termina depois
		expect(await result.saving).toBe(true)
		expect(api.uploadFragments).toHaveBeenCalledWith(7, 'etag12345678', FRAG)
		expect(stages).toContain('download')
		expect(stages.indexOf('convert')).toBeGreaterThan(stages.indexOf('download'))
		expect(stages.indexOf('save')).toBeGreaterThan(stages.indexOf('convert'))
		expect(stages).not.toContain('prepare')
	})

	it('cache corrompido: cai para o IFC original', async () => {
		const { api, ops } = setup(
			{ fetchFragments: vi.fn().mockResolvedValue({ data: FRAG, etag: 'e', source: 'user' }) },
			{ loadFragments: vi.fn().mockRejectedValue(new Error('formato inválido')) },
		)
		const result = await loadModel(7, ops, api)
		expect(result).toMatchObject({ source: 'ifc', cacheRejected: true })
		expect(api.fetchContent).toHaveBeenCalledOnce()
		expect(await result.saving).toBe(true)
	})

	it('"recarregar do original" ignora o cache', async () => {
		const { api, ops } = setup({ fetchFragments: vi.fn().mockResolvedValue({ data: FRAG, etag: 'e', source: 'shared' }) })
		const result = await loadModel(7, ops, api, { fromOriginal: true })
		expect(api.fetchFragments).not.toHaveBeenCalled()
		expect(result.source).toBe('ifc')
		await result.saving
	})

	it('falha ao guardar o cache não atrapalha quem já vê o modelo', async () => {
		const { api, ops } = setup({ uploadFragments: vi.fn().mockRejectedValue(new Error('rede')) })
		const result = await loadModel(7, ops, api)
		expect(result.source).toBe('ifc')
		expect(await result.saving).toBe(false)
	})

	it('etag desatualizado (arquivo mudou durante a conversão): modelo mostrado, cache não guardado', async () => {
		const { api, ops } = setup({ uploadFragments: vi.fn().mockResolvedValue(false) })
		const result = await loadModel(7, ops, api)
		expect(await result.saving).toBe(false)
	})

	it('erro do servidor ao baixar o IFC chega a quem chamou', async () => {
		const { api, ops } = setup({ fetchContent: vi.fn().mockRejectedValue(new Error('404')) })
		await expect(loadModel(7, ops, api)).rejects.toThrow('404')
		expect(ops.convertIfc).not.toHaveBeenCalled()
	})

	it('falha na conversão chega a quem chamou e nada é enviado', async () => {
		const { api, ops } = setup({}, { convertIfc: vi.fn().mockRejectedValue(new Error('IFC inválido')) })
		await expect(loadModel(7, ops, api)).rejects.toThrow('IFC inválido')
		expect(api.uploadFragments).not.toHaveBeenCalled()
	})
})
