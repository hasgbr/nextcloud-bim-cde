/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { describe, expect, it } from 'vitest'
import { auditCsv, csvField } from './csv.ts'

describe('csv', () => {
	it('aspas só quando precisa', () => {
		expect(csvField('simples')).toBe('simples')
		expect(csvField('a,b')).toBe('"a,b"')
		expect(csvField('diz "oi"')).toBe('"diz ""oi"""')
		expect(csvField('linha\nnova')).toBe('"linha\nnova"')
	})

	it('neutraliza fórmulas (injeção de CSV)', () => {
		expect(csvField('=HYPERLINK("x")')).toBe('"\'=HYPERLINK(""x"")"')
		expect(csvField('+1')).toBe("'+1")
		expect(csvField('@SUM(A1)')).toBe("'@SUM(A1)")
	})

	it('auditoria com cabeçalho, BOM e datas ISO', () => {
		const csv = auditCsv([{ id: 3, actor: 'gestor1', action: 'member.added', objectType: 'member', objectId: '9', data: { role: 'reader' }, createdAt: 0 }])
		const lines = csv.split('\r\n')
		expect(lines[0]).toBe('﻿id,created_at,actor,action,object_type,object_id,data')
		expect(lines[1]).toBe('3,1970-01-01T00:00:00.000Z,gestor1,member.added,member,9,"{""role"":""reader""}"')
	})

	it('escapa ponto e vírgula dentro do JSON (planilhas pt_BR)', () => {
		const csv = auditCsv([{ id: 1, createdAt: 0, actor: 'a', action: 'acl.set', objectType: 'acl_rule', objectId: '1', data: { path: 'x;=1+1' } }])
		expect(csv).not.toContain(';')
		expect(JSON.parse(csv.split('\r\n')[1].split(',').slice(6).join(',').replace(/^"|"$/g, '').replace(/""/g, '"'))).toEqual({ path: 'x;=1+1' })
	})
})
