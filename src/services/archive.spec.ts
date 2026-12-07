/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, s: string) => s }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => p }))
vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))

import axios from '@nextcloud/axios'
import { archiveApi, dateOf, retentionLabel } from './archive.ts'

describe('archive', () => {
	it('has a label for every retention status', () => {
		for (const s of ['ok', 'expiring', 'expired'] as const) {
			expect(retentionLabel(s)).not.toBe('')
		}
	})

	it('formats dates and the missing date', () => {
		expect(dateOf(null)).toBe('—')
		expect(dateOf(0)).toBe('1970-01-01')
		expect(dateOf(1767225600)).toBe('2026-01-01')
	})

	it('calls the routes of the project', async () => {
		const request = vi.mocked(axios.request)
		request.mockResolvedValue({ data: { ok: true } } as never)
		await archiveApi.archive(3, 9, 'fim')
		expect(request).toHaveBeenLastCalledWith(expect.objectContaining({ method: 'POST', url: '/apps/bimcde/api/v1/projects/3/containers/9/archive', data: { reason: 'fim' } }))
		await archiveApi.setRetention(3, 10)
		expect(request).toHaveBeenLastCalledWith(expect.objectContaining({ method: 'PUT', url: '/apps/bimcde/api/v1/projects/3/retention', data: { years: 10 } }))
		await archiveApi.close(3, '')
		expect(request).toHaveBeenLastCalledWith(expect.objectContaining({ method: 'POST', url: '/apps/bimcde/api/v1/projects/3/close' }))
	})

	it('turns a failure into an error with the server message', async () => {
		vi.mocked(axios.request).mockRejectedValue({ response: { status: 409, data: { message: 'Em uso' } } })
		await expect(archiveApi.closure(3)).rejects.toMatchObject({ message: 'Em uso', status: 409 })
	})
})
