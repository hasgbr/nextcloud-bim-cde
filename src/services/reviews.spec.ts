/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, s: string, v?: Record<string, string>) => s.replace(/\{(\w+)\}/g, (_m, k: string) => String(v?.[k] ?? '')) }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (p: string) => p }))
vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))

import { decisionLabel, parseChanges, reviewsApi, reviewStatusLabel, sizeText } from './reviews.ts'

describe('reviews', () => {
	it('splits the requested changes by line and drops blanks', () => {
		expect(parseChanges('Add legend\n\n  Check scale  \n')).toEqual(['Add legend', 'Check scale'])
		expect(parseChanges('')).toEqual([])
	})

	it('has a label for every status', () => {
		for (const s of ['freezing', 'pending', 'approving', 'approved', 'rejected', 'cancelled', 'failed'] as const) {
			expect(reviewStatusLabel(s)).not.toBe('')
		}
	})

	it('points the content link at the project review route', () => {
		expect(reviewsApi.contentUrl(7, 12)).toBe('/apps/bimcde/api/v1/projects/7/reviews/12/content')
	})

	it('has a label for every recorded decision and keeps unknown ones readable', () => {
		for (const d of ['submitted', 'approved', 'rejected', 'cancelled', 'withdrawn', 'authorized', 'accepted', 'archived']) {
			expect(decisionLabel(d)).not.toBe(d)
		}
		expect(decisionLabel('something_new')).toBe('something_new')
	})

	it('formats sizes in readable units', () => {
		expect(sizeText(0)).toBe('0 B')
		expect(sizeText(1023)).toBe('1023 B')
		expect(sizeText(1536)).toBe('1.5 KB')
		expect(sizeText(5 * 1024 * 1024)).toBe('5.0 MB')
	})
})

describe('autoCheckLabel', () => {
	it('names every automatic check and the IFC schema found', async () => {
		const { autoCheckLabel } = await import('./reviews.ts')
		expect(autoCheckLabel({ key: 'name', ok: true, blocking: false })).not.toBe('name')
		expect(autoCheckLabel({ key: 'integrity', ok: true, blocking: false })).not.toBe('integrity')
		expect(autoCheckLabel({ key: 'ifc_schema', ok: true, blocking: false, found: ['IFC4', 'IFC4X3'], readable: true })).toContain('IFC4, IFC4X3')
		expect(autoCheckLabel({ key: 'ifc_schema', ok: false, blocking: true, found: [], readable: false })).toContain('could not be read')
		expect(autoCheckLabel({ key: 'other', ok: true, blocking: false })).toBe('other')
	})
})
