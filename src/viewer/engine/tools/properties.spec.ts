/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { describe, expect, it } from 'vitest'
import { formatValue, toElementProperties } from './properties.ts'

const labels = { yes: 'Sim', no: 'Não' }

const wall = {
	_category: { value: 'IFCWALL' },
	_localId: { value: 49 },
	_guid: { value: '39IODpUC1BCx4DSCDTq_pr' },
	Name: { value: 'Parede P0-1', type: 'IFCLABEL' },
	PredefinedType: { value: 'STANDARD', type: 'IFCLABEL' },
	Description: { value: null },
	ContainedInStructure: [{ _category: { value: 'IFCBUILDINGSTOREY' } }],
	IsDefinedBy: [{
		_category: { value: 'IFCPROPERTYSET' },
		Name: { value: 'Pset_WallCommon', type: 'IFCLABEL' },
		HasProperties: [
			{ Name: { value: 'IsExternal' }, NominalValue: { value: true, type: 'IFCBOOLEAN' } },
			{ Name: { value: 'Reference' }, NominalValue: { value: 'PAR-01', type: 'IFCIDENTIFIER' } },
		],
		DefinesOccurrence: ['[circular]'],
	}, {
		_category: { value: 'IFCELEMENTQUANTITY' },
		Name: { value: 'Qto_WallBaseQuantities' },
		Quantities: [{ Name: { value: 'NetVolume' }, VolumeValue: { value: 1.2000000000000002, type: 'IFCVOLUMEMEASURE' } }],
	}],
}

describe('formatValue', () => {
	it('formata booleano, número, texto e vazio', () => {
		expect(formatValue({ value: true }, labels)).toBe('Sim')
		expect(formatValue({ value: false }, labels)).toBe('Não')
		expect(formatValue({ value: 0.30000000000000004 }, labels)).toBe('0.3')
		expect(formatValue({ value: 'x' }, labels)).toBe('x')
		expect(formatValue({ value: null }, labels)).toBe('')
		expect(formatValue(undefined, labels)).toBe('')
	})
})

describe('toElementProperties', () => {
	const props = toElementProperties(wall, labels)

	it('lê identificação', () => {
		expect(props.localId).toBe(49)
		expect(props.guid).toBe('39IODpUC1BCx4DSCDTq_pr')
		expect(props.category).toBe('IFCWALL')
		expect(props.name).toBe('Parede P0-1')
	})

	it('mostra só atributos preenchidos, sem relações nem nome', () => {
		expect(props.attributes).toEqual([{ name: 'PredefinedType', value: 'STANDARD' }])
	})

	it('monta Psets e quantidades', () => {
		expect(props.psets).toEqual([
			{ name: 'Pset_WallCommon', rows: [{ name: 'IsExternal', value: 'Sim' }, { name: 'Reference', value: 'PAR-01' }] },
			{ name: 'Qto_WallBaseQuantities', rows: [{ name: 'NetVolume', value: '1.2' }] },
		])
	})

	it('aceita item sem GlobalId nem Psets', () => {
		const bare = toElementProperties({ _category: { value: 'IFCPROPERTYSET' }, _localId: { value: 3 }, _guid: { value: null } }, labels)
		expect(bare.guid).toBeNull()
		expect(bare.psets).toEqual([])
		expect(bare.name).toBeNull()
	})
})
