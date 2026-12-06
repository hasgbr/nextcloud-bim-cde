/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { kindOf } from './fileKind.ts'

describe('kindOf', () => {
	it('reconhece pela extensão, sem diferenciar caixa', () => {
		expect(kindOf('arquitetura.ifc')).toBe('ifc')
		expect(kindOf('PRANCHA.PDF')).toBe('pdf')
		expect(kindOf('foto.JPG')).toBe('image')
		expect(kindOf('foto.jpeg')).toBe('image')
		expect(kindOf('planta.png')).toBe('image')
	})
	it('não abre o que não conhece', () => {
		expect(kindOf('notas.txt')).toBe('unknown')
		expect(kindOf('semextensao')).toBe('unknown')
		expect(kindOf('.pdf.bak')).toBe('unknown')
	})
})
