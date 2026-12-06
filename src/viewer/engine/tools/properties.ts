/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Converte os dados crus de um item (`FragmentsModel.getItemsData`) em linhas de propriedades
 * para o painel: atributos do IFC e conjuntos de propriedades (Psets / quantidades).
 * Módulo puro (sem DOM, sem three) para ser testável com vitest.
 */

/** Valor IFC como o fragments entrega: `{ value, type }`. */
interface RawValue {
	value: unknown
	type?: string
}

/** Item cru: atributos são `RawValue`, relações são listas de itens. */
export type RawItem = Record<string, unknown>

export interface PropertyRow {
	name: string
	value: string
}

export interface PropertySet {
	name: string
	rows: PropertyRow[]
}

export interface ElementProperties {
	/** Id local do item no modelo. */
	localId: number
	/** GlobalId do IFC (22 caracteres), se o item tiver. */
	guid: string | null
	/** Categoria IFC (ex.: IFCWALL). */
	category: string
	/** Atributo `Name`, se houver. */
	name: string | null
	/** Atributos próprios do elemento (menos os de identificação). */
	attributes: PropertyRow[]
	/** Conjuntos de propriedades e de quantidades. */
	psets: PropertySet[]
}

/** Textos fixos que o formatador não pode traduzir sozinho (vêm da interface). */
export interface FormatLabels {
	yes: string
	no: string
}

/** Atributos que o painel mostra em cabeçalho, ou que são internos do fragments. */
const SKIPPED = new Set(['Name', 'GlobalId'])

/**
 *
 * @param v valor a examinar
 */
function isRawValue(v: unknown): v is RawValue {
	return typeof v === 'object' && v !== null && !Array.isArray(v) && 'value' in v
}

/**
 *
 * @param v valor a examinar
 */
function unwrap(v: unknown): unknown {
	return isRawValue(v) ? v.value : undefined
}

/**
 * Formata um valor IFC para exibição.
 *
 * @param raw valor cru (`{ value, type }`) ou qualquer outro
 * @param labels textos de sim/não
 * @return texto, ou string vazia quando não há valor
 */
export function formatValue(raw: unknown, labels: FormatLabels): string {
	const value = unwrap(raw)
	if (value === null || value === undefined) {
		return ''
	}
	if (typeof value === 'boolean') {
		return value ? labels.yes : labels.no
	}
	if (typeof value === 'number') {
		// 3 casas bastam para medidas de obra e evitam 0.30000000000000004
		return String(Math.round(value * 1000) / 1000)
	}
	return String(value)
}

/**
 * Valor de uma propriedade: `NominalValue` (valor simples) ou o primeiro campo `*Value` (quantidades).
 *
 * @param prop propriedade crua
 * @param labels textos de sim/não
 */
function propertyValue(prop: RawItem, labels: FormatLabels): string {
	if ('NominalValue' in prop) {
		return formatValue(prop.NominalValue, labels)
	}
	if (Array.isArray(prop.EnumerationValues)) {
		return prop.EnumerationValues.map((v) => formatValue(v, labels)).filter((s) => s !== '').join(', ')
	}
	for (const key of Object.keys(prop)) {
		if (key.endsWith('Value') && !key.startsWith('_')) {
			return formatValue(prop[key], labels)
		}
	}
	return ''
}

/**
 *
 * @param item item cru do fragments
 */
function nameOf(item: RawItem): string {
	return String(unwrap(item.Name) ?? '')
}

/**
 *
 * @param v valor a examinar
 */
function asItems(v: unknown): RawItem[] {
	return Array.isArray(v) ? v.filter((x): x is RawItem => typeof x === 'object' && x !== null) : []
}

/**
 * Monta as propriedades de um item.
 *
 * @param item item cru com a relação `IsDefinedBy` carregada
 * @param labels textos de sim/não
 * @return propriedades prontas para o painel
 */
export function toElementProperties(item: RawItem, labels: FormatLabels): ElementProperties {
	const attributes: PropertyRow[] = []
	for (const [key, raw] of Object.entries(item)) {
		if (key.startsWith('_') || SKIPPED.has(key) || !isRawValue(raw)) {
			continue
		}
		const value = formatValue(raw, labels)
		if (value !== '') {
			attributes.push({ name: key, value })
		}
	}

	const psets: PropertySet[] = []
	for (const definition of asItems(item.IsDefinedBy)) {
		const props = asItems(definition.HasProperties).length > 0 ? asItems(definition.HasProperties) : asItems(definition.Quantities)
		const rows = props
			.map((prop) => ({ name: nameOf(prop), value: propertyValue(prop, labels) }))
			.filter((row) => row.name !== '')
		if (rows.length > 0) {
			psets.push({ name: nameOf(definition), rows })
		}
	}

	const guid = unwrap(item._guid)
	return {
		localId: Number(unwrap(item._localId)),
		guid: typeof guid === 'string' ? guid : null,
		category: String(unwrap(item._category) ?? ''),
		name: nameOf(item) || null,
		attributes,
		psets,
	}
}
