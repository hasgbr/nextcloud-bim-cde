/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Principal } from '../types.ts'

import { describe, expect, it } from 'vitest'
import { selfMatches, selfPrincipal, withSelf } from './principals.ts'

const me = { uid: 'gestor1', displayName: 'Gestora Exemplo' }
const other: Principal = { type: 'user', id: 'ele1', label: 'Eletricista', subline: 'ele1' }

describe('própria conta na escolha de participantes', () => {
	it('combina por id ou nome, sem diferenciar maiúsculas', () => {
		expect(selfMatches(me, 'GEST')).toBe(true)
		expect(selfMatches(me, 'exemplo')).toBe(true)
		expect(selfMatches(me, 'ele')).toBe(false)
		expect(selfMatches(me, '  ')).toBe(false)
	})

	it('entra no topo quando o núcleo não a trouxe', () => {
		expect(withSelf([other], 'ge', me)).toEqual([selfPrincipal(me), other])
		expect(withSelf([other], 'ele', me)).toEqual([other])
		expect(withSelf([other], 'ge', null)).toEqual([other])
	})

	it('não duplica quando o núcleo já a trouxe', () => {
		const list: Principal[] = [{ type: 'user', id: 'gestor1', label: 'Gestora Exemplo', subline: 'gestor1' }]
		expect(withSelf(list, 'gestor', me)).toBe(list)
	})

	it('usa o id quando não há nome de exibição', () => {
		expect(selfPrincipal({ uid: 'gestor1', displayName: null }).label).toBe('gestor1')
	})
})
