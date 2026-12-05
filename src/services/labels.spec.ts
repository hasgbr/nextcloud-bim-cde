/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { actionLabel, letterText, permissionText, roleLabel, subjectText } from './labels.ts'

describe('labels (strings-fonte em inglês, sem tradução carregada)', () => {
	it('permissões em palavras', () => {
		expect(permissionText(null)).toBe('no access')
		expect(permissionText(0)).toBe('no access')
		expect(permissionText(1)).toBe('read')
		expect(permissionText(1 | 4)).toBe('read, create')
		expect(permissionText(31)).toBe('read, change, create, delete, share')
	})

	it('letras de regra sempre incluem ler', () => {
		expect(letterText('r')).toBe('read')
		expect(letterText('wc')).toBe('read, change, create')
		expect(letterText('rwcd')).toBe('read, change, create, delete')
	})

	it('sujeitos de regra', () => {
		expect(subjectText('team:ELE')).toBe('Team ELE')
		expect(subjectText('role:lead')).toBe('Lead appointed party')
		expect(subjectText('role:team_member@team:ARQ')).toBe('Task team member of team ARQ')
		expect(subjectText('outra coisa')).toBe('outra coisa')
	})

	it('papéis e ações desconhecidos aparecem como código', () => {
		expect(roleLabel('admin')).toBe('CDE administrator')
		expect(roleLabel('xyz')).toBe('xyz')
		expect(actionLabel('member.added')).toBe('Participation added')
		expect(actionLabel('nova.acao')).toBe('nova.acao')
	})
})
