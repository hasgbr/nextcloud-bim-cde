/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { afterEach, describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, s: string) => s }))
vi.mock('@nextcloud/router', () => ({ generateOcsUrl: (p: string) => p }))
vi.mock('@nextcloud/axios', () => ({ default: { get: vi.fn() } }))

import axios from '@nextcloud/axios'
import { downloadFile } from './api.ts'

describe('downloadFile', () => {
	afterEach(() => {
		vi.restoreAllMocks()
	})

	it('downloads through axios (CSRF token) and names the file after Content-Disposition', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({ data: new Blob(['x']), headers: { 'content-disposition': 'attachment; filename="report 1.pdf"' } })
		URL.createObjectURL = vi.fn(() => 'blob:x')
		URL.revokeObjectURL = vi.fn()
		const names: string[] = []
		vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function(this: HTMLAnchorElement) {
			names.push(this.download)
		})
		await downloadFile('/apps/bimcde/x', 'fallback.pdf')
		expect(axios.get).toHaveBeenCalledWith('/apps/bimcde/x', { responseType: 'blob' })
		expect(names).toEqual(['report 1.pdf'])
	})

	it('falls back to the given name and turns a failure into a readable error', async () => {
		vi.mocked(axios.get).mockResolvedValueOnce({ data: new Blob(['x']), headers: {} })
		URL.createObjectURL = vi.fn(() => 'blob:x')
		URL.revokeObjectURL = vi.fn()
		const names: string[] = []
		vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function(this: HTMLAnchorElement) {
			names.push(this.download)
		})
		await downloadFile('/apps/bimcde/x', 'fallback.pdf')
		expect(names).toEqual(['fallback.pdf'])
		vi.mocked(axios.get).mockRejectedValueOnce({ response: { status: 412 } })
		await expect(downloadFile('/apps/bimcde/x', 'f.pdf')).rejects.toMatchObject({ message: 'The file could not be downloaded.', status: 412 })
	})
})
