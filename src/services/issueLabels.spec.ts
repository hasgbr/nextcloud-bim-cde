/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { eventLabel, priorityLabel, statusLabel, typeLabel } from './issueLabels.ts'

describe('rótulos de apontamento', () => {
	it('traduz os códigos padrão e mantém os personalizados', () => {
		expect(statusLabel('in_progress')).toBe('In progress')
		expect(typeLabel('rfi')).toBe('Request for information')
		expect(priorityLabel('critical')).toBe('Critical')
		expect(eventLabel('status_updated')).toBe('changed the status')
		expect(statusLabel('em_analise')).toBe('em_analise')
		expect(statusLabel(null)).toBe('')
	})
})
