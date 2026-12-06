/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import type { SpatialNode } from './tree.ts'

import { describe, expect, it } from 'vitest'
import { buildTree, collectLocalIds } from './tree.ts'

// mesma forma que o fragments devolve para o IFC de exemplo (ver docs/research/thatopen.md)
const spatial: SpatialNode = {
	category: 'IFCPROJECT',
	localId: null,
	children: [{
		category: null,
		localId: 1,
		children: [{
			category: 'IFCSITE',
			localId: null,
			children: [{
				category: null,
				localId: 12,
				children: [{
					category: 'IFCBUILDING',
					localId: null,
					children: [{
						category: null,
						localId: 13,
						children: [{
							category: 'IFCBUILDINGSTOREY',
							localId: null,
							children: [{
								category: null,
								localId: 16,
								children: [
									{ category: 'IFCWALL', localId: null, children: [{ category: null, localId: 49 }, { category: null, localId: 72 }] },
									{ category: 'IFCSLAB', localId: null, children: [{ category: null, localId: 134 }] },
								],
							}],
						}],
					}],
				}],
			}],
		}],
	}],
}

const names = new Map([[1, 'Obra Exemplo'], [12, 'Terreno'], [13, 'Edificio'], [16, 'Pavimento 0'], [49, 'Parede 1'], [72, 'Parede 2'], [134, 'Piso']])
const geometry = new Set([49, 72, 134])

describe('collectLocalIds', () => {
	it('junta todos os itens sem repetir', () => {
		expect(collectLocalIds(spatial).sort((a, b) => a - b)).toEqual([1, 12, 13, 16, 49, 72, 134])
	})
})

describe('buildTree', () => {
	const tree = buildTree(spatial, names, geometry, 'm1')

	it('funde categoria espacial com o item e usa o nome', () => {
		expect(tree.label).toBe('Obra Exemplo')
		expect(tree.category).toBe('IFCPROJECT')
		expect(tree.children.map((c) => [c.label, c.category])).toEqual([['Terreno', 'IFCSITE']])
		const storey = tree.children[0].children[0].children[0]
		expect(storey.label).toBe('Pavimento 0')
		expect(storey.category).toBe('IFCBUILDINGSTOREY')
	})

	it('agrupa elementos por categoria dentro do pavimento', () => {
		const storey = tree.children[0].children[0].children[0]
		expect(storey.children.map((g) => [g.label, g.group, g.children.length])).toEqual([['IFCWALL', true, 2], ['IFCSLAB', true, 1]])
		expect(storey.children[0].children.map((w) => w.label)).toEqual(['Parede 1', 'Parede 2'])
	})

	it('acumula os ids com geometria em cada ramo', () => {
		expect(tree.ids.sort((a, b) => a - b)).toEqual([49, 72, 134])
		const storey = tree.children[0].children[0].children[0]
		expect(storey.children[0].ids).toEqual([49, 72])
	})

	it('usa a categoria quando o item não tem nome e gera chaves únicas', () => {
		const t2 = buildTree(spatial, new Map(), geometry, 'm2')
		expect(t2.label).toBe('IFCPROJECT')
		const keys: string[] = []
		const walk = (n: typeof t2): void => {
			keys.push(n.key)
			n.children.forEach(walk)
		}
		walk(t2)
		expect(new Set(keys).size).toBe(keys.length)
	})
})
