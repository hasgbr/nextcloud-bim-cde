/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Árvore espacial para o painel (Projeto › Terreno › Edifício › Pavimento › elementos).
 *
 * O fragments devolve a estrutura alternando nós de *categoria* (`{ category, localId: null }`)
 * e nós de *item* (`{ category: null, localId }`). Aqui os dois são fundidos: categorias
 * espaciais (site, building, storey…) viram o tipo do item que está logo abaixo; as demais
 * (parede, laje…) viram um grupo que reúne os elementos daquele tipo no pavimento.
 */

/** Nó como `FragmentsModel.getSpatialStructure()` devolve. */
export interface SpatialNode {
	category: string | null
	localId: number | null
	children?: SpatialNode[]
}

export interface TreeNode {
	/** Chave única na árvore (para expandir/recolher). */
	key: string
	/** Nome do item (atributo `Name`) ou, na falta dele, a categoria. */
	label: string
	category: string
	/** Id local do item; nulo nos grupos por categoria. */
	localId: number | null
	children: TreeNode[]
	/** Ids de todos os itens desta ramificação que têm geometria (o que a visibilidade afeta). */
	ids: number[]
	/** Verdadeiro nos grupos por categoria (não são itens do modelo). */
	group: boolean
}

/** Categorias que descrevem a hierarquia do projeto, não elementos construtivos. */
const SPATIAL = new Set([
	'IFCPROJECT',
	'IFCSITE',
	'IFCBUILDING',
	'IFCBUILDINGSTOREY',
	'IFCSPACE',
	'IFCFACILITY',
	'IFCFACILITYPART',
	'IFCBRIDGE',
	'IFCROAD',
	'IFCRAILWAY',
	'IFCMARINEFACILITY',
	'IFCSPATIALZONE',
])

/**
 * Ids de todos os itens que aparecem na árvore (para buscar os nomes de uma vez).
 *
 * @param root raiz da estrutura espacial
 * @return ids locais, sem repetição
 */
export function collectLocalIds(root: SpatialNode): number[] {
	const ids = new Set<number>()
	const walk = (node: SpatialNode): void => {
		if (node.localId !== null) {
			ids.add(node.localId)
		}
		node.children?.forEach(walk)
	}
	walk(root)
	return [...ids]
}

/**
 * Converte a estrutura do fragments na árvore do painel.
 *
 * @param root raiz devolvida por `getSpatialStructure()`
 * @param names nome (atributo `Name`) de cada id local
 * @param geometry ids que têm geometria desenhável
 * @param prefix prefixo das chaves (ex.: id do modelo), para não colidir entre modelos
 * @return árvore pronta; a raiz é o projeto
 */
export function buildTree(root: SpatialNode, names: Map<number, string>, geometry: Set<number>, prefix = ''): TreeNode {
	let counter = 0
	// eslint-disable-next-line prefer-const
	let convert: (node: SpatialNode, parentCategory: string) => TreeNode[]
	const make = (node: SpatialNode, category: string): TreeNode => {
		const children: TreeNode[] = []
		for (const child of node.children ?? []) {
			children.push(...convert(child, category))
		}
		const own = node.localId !== null && geometry.has(node.localId) ? [node.localId] : []
		const ids = [...own, ...children.flatMap((c) => c.ids)]
		return {
			key: `${prefix}:${counter++}`,
			label: node.localId !== null ? (names.get(node.localId) || category) : category,
			category,
			localId: node.localId,
			children,
			ids,
			group: node.localId === null,
		}
	}
	/**
	 * Converte um nó; devolve lista porque um nó de categoria espacial se funde com o filho.
	 *
	 * @param node nó a converter
	 * @param parentCategory categoria herdada do pai
	 */
	convert = (node, parentCategory) => {
		if (node.localId === null) {
			const category = node.category ?? parentCategory
			if (SPATIAL.has(category)) {
				// os filhos do nó de categoria espacial são os itens dessa categoria
				return (node.children ?? []).flatMap((child) => convert(child, category))
			}
			return [make(node, category)]
		}
		return [make(node, node.category ?? parentCategory)]
	}
	const top = convert(root, root.category ?? '')
	if (top.length === 1) {
		return top[0]
	}
	// estrutura sem projeto único: cria uma raiz sintética
	return { key: `${prefix}:root`, label: '', category: '', localId: null, children: top, ids: top.flatMap((n) => n.ids), group: true }
}
