/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it, vi } from 'vitest'

vi.mock('@nextcloud/l10n', () => ({ t: (_app: string, text: string) => text }))
vi.mock('@nextcloud/axios', () => ({ default: { request: vi.fn() } }))
vi.mock('@nextcloud/router', () => ({ generateUrl: (u: string) => u }))

import type { NamingConvention } from './naming.ts'

import { blankField, exampleName, parseCodes } from './naming.ts'

describe('naming', () => {
	it('lê códigos separados por linha, vírgula, ponto e vírgula ou espaço, sem repetir', () => {
		expect(parseCodes('A, B;C\nD  E\n\nA')).toEqual(['A', 'B', 'C', 'D', 'E'])
		expect(parseCodes('')).toEqual([])
	})

	it('monta um nome de exemplo com o delimitador da convenção', () => {
		const c: NamingConvention = {
			delimiter: '_',
			fields: [
				{ ...blankField(1), codes: ['OBR1'] },
				{ ...blankField(2), charset: 'digits', min: 4 },
				{ ...blankField(3), charset: 'upper_alnum', min: 2 },
			],
		}
		expect(exampleName(c)).toBe('OBR1_0000_ZZ.ifc')
	})
})
