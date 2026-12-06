/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { beforeEach, describe, expect, it, vi } from 'vitest'

const letters: Record<string, string> = {}
vi.mock('@nextcloud/l10n', () => ({
	t: (_app: string, text: string) => letters[text] ?? text,
}))

import type { RevisionState } from './stateFormatter.ts'

import { revisionCode, revisionLabel, stateLetter } from './stateFormatter.ts'

function s(state: RevisionState['state'], sharedRev = 0, publishedRev = 0, wipVersion = 0, archivedRev = 0): RevisionState {
	return { state, sharedRev, publishedRev, wipVersion, archivedRev }
}

// E → C01 → C02.01 → C02.02 → C02 → P01 → C03 → P02 (o mesmo ciclo do teste em PHP)
const CYCLE: RevisionState[] = [
	s('wip'),
	s('shared', 1),
	s('wip', 1, 0, 1),
	s('wip', 1, 0, 2),
	s('shared', 2),
	s('published', 2, 1),
	s('shared', 3, 1),
	s('published', 3, 2),
]

describe('stateFormatter', () => {
	beforeEach(() => {
		for (const k of Object.keys(letters)) {
			delete letters[k]
		}
	})

	it('pt_BR: E C01 C02.01 C02.02 C02 P01 C03 P02', () => {
		Object.assign(letters, { 'state-letter:wip': 'E', 'state-letter:shared': 'C', 'state-letter:published': 'P', 'state-letter:archived': 'A' })
		expect(CYCLE.map(revisionCode)).toEqual(['E', 'C01', 'C02.01', 'C02.02', 'C02', 'P01', 'C03', 'P02'])
	})

	it('en (sem tradução): W S01 S02.01 S02.02 S02 P01 S03 P02', () => {
		expect(CYCLE.map(revisionCode)).toEqual(['W', 'S01', 'S02.01', 'S02.02', 'S02', 'P01', 'S03', 'P02'])
	})

	it('arquivado mostra A e a revisão em que foi arquivado', () => {
		expect(revisionCode(s('archived', 3, 2, 0, 2))).toBe('A02')
		expect(revisionCode(s('archived'))).toBe('A00')
	})

	it('um idioma que traduz só parte das letras cai no inglês nas outras', () => {
		letters['state-letter:wip'] = 'T'
		expect(stateLetter('wip')).toBe('T')
		expect(stateLetter('shared')).toBe('S')
	})

	it('o rótulo junta código e nome', () => {
		expect(revisionLabel(s('shared', 2))).toBe('S02 — Shared')
	})
})
