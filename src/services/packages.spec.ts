/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { DeliveryPackage } from './packages.ts'

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, s: string) => s }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => p }))
vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))

import axios from '@nextcloud/axios'
import { hasProcessing, packagesApi, packageStatusLabel } from './packages.ts'

describe('packages', () => {
	it('has a label for every status', () => {
		for (const s of ['draft', 'submitted', 'authorized', 'accepting', 'accepted', 'rejected'] as const) {
			expect(packageStatusLabel(s)).not.toBe('')
		}
	})

	it('points the report link at the package route', () => {
		expect(packagesApi.transmittalUrl(3, 9)).toBe('/apps/bimcde/api/v1/projects/3/packages/9/transmittal')
	})

	it('follows only packages that are being published', () => {
		expect(hasProcessing([{ status: 'accepted' }, { status: 'authorized' }] as DeliveryPackage[])).toBe(false)
		expect(hasProcessing([{ status: 'accepted' }, { status: 'accepting' }] as DeliveryPackage[])).toBe(true)
	})

	it('sends the whole package decision in one call and turns server errors into ApiError', async () => {
		vi.mocked(axios.request).mockResolvedValueOnce({ data: { id: 1 } })
		await packagesApi.reject(3, 1, 'wrong scale')
		expect(axios.request).toHaveBeenCalledWith(expect.objectContaining({ method: 'POST', url: '/apps/bimcde/api/v1/projects/3/packages/1/reject', data: { reason: 'wrong scale' } }))
		vi.mocked(axios.request).mockRejectedValueOnce({ response: { status: 409, data: { message: 'Already decided' } } })
		await expect(packagesApi.accept(3, 1)).rejects.toMatchObject({ message: 'Already decided', status: 409 })
	})
})
