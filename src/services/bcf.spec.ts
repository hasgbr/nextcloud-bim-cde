/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { buildFilter, dateFromApi, dateToApi } from './bcf.ts'

describe('buildFilter', () => {
	it('sem filtros não gera $filter', () => {
		expect(buildFilter({})).toBeUndefined()
	})

	it('combina com "and" e duplica aspas', () => {
		expect(buildFilter({ status: 'open', assignee: "o'brien", label: 'estrutura' }))
			.toBe("topic_status eq 'open' and assigned_to eq 'o''brien' and labels/any(l:l eq 'estrutura')")
	})
})

describe('datas', () => {
	it('converte entre campo de data e API', () => {
		expect(dateToApi('2026-12-31')).toBe('2026-12-31T00:00:00Z')
		expect(dateToApi('')).toBeNull()
		expect(dateToApi('31/12/2026')).toBeNull()
		expect(dateFromApi('2026-12-31T00:00:00Z')).toBe('2026-12-31')
		expect(dateFromApi(null)).toBe('')
	})
})
