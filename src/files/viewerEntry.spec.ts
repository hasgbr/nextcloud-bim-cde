/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { canOpenInViewer, viewerPath } from './viewerEntry.ts'

describe('canOpenInViewer', () => {
	it('aceita IFC, PDF e imagens dentro de uma obra, sem diferenciar caixa', () => {
		expect(canOpenInViewer('/CDE/OBR1 – Publicado/arq.ifc', 'arq.ifc')).toBe(true)
		expect(canOpenInViewer('/CDE/OBR1 – CDE/02_PUBLICADO/ARQ/prancha.PDF', 'prancha.PDF')).toBe(true)
		expect(canOpenInViewer('/CDE/OBR1 – Em andamento – ELE/foto.jpeg', 'foto.jpeg')).toBe(true)
		expect(canOpenInViewer('/CDE/OBR1 – CDE/planta.png', 'planta.png')).toBe(true)
	})
	it('recusa arquivos fora de obra e tipos que o visualizador não abre', () => {
		expect(canOpenInViewer('/Documentos/arq.ifc', 'arq.ifc')).toBe(false)
		expect(canOpenInViewer('/CDEX/arq.ifc', 'arq.ifc')).toBe(false)
		expect(canOpenInViewer('/CDE/OBR1 – CDE/notas.txt', 'notas.txt')).toBe(false)
		expect(canOpenInViewer('/CDE/OBR1 – CDE/semextensao', 'semextensao')).toBe(false)
		expect(canOpenInViewer('/CDE/OBR1 – CDE/.pdf', '.pdf')).toBe(false)
	})
})

describe('viewerPath', () => {
	it('monta o endereço com obra e arquivos', () => {
		expect(viewerPath([7])).toBe('/apps/bimcde/viewer?files=7')
		expect(viewerPath([7, 9], 'OBR1')).toBe('/apps/bimcde/viewer?project=OBR1&files=7%2C9')
		expect(viewerPath([], 'OBR1')).toBe('/apps/bimcde/viewer?project=OBR1')
		expect(viewerPath([])).toBe('/apps/bimcde/viewer')
	})
})
