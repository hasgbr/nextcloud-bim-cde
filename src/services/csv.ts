/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Exportação CSV da auditoria (RFC 4180, separador vírgula, BOM UTF-8 para planilhas).
 */
import type { AuditEntry } from '../types.ts'

/**
 * Campo CSV entre aspas quando precisa. Fórmulas (`=`, `+`, `-`, `@`, tab, CR no início) ganham
 * um apóstrofo, para a planilha não executar texto vindo de dados (injeção de CSV).
 *
 * @param value valor
 */
export function csvField(value: string): string {
	let v = value
	if (/^[=+\-@\t\r]/.test(v)) {
		v = "'" + v
	}
	return /[",\r\n]/.test(v) ? '"' + v.replace(/"/g, '""') + '"' : v
}

/**
 * Trilha de auditoria em CSV. Datas em ISO 8601 (UTC); códigos neutros de idioma.
 *
 * @param entries registros
 */
export function auditCsv(entries: AuditEntry[]): string {
	const head = ['id', 'created_at', 'actor', 'action', 'object_type', 'object_id', 'data']
	const rows = entries.map((e) => [
		String(e.id),
		new Date(e.createdAt * 1000).toISOString(),
		e.actor ?? '',
		e.action,
		e.objectType ?? '',
		e.objectId ?? '',
		// `;` escapado: planilhas em pt_BR separam colunas por ponto e vírgula, e um `;=...` dentro
		// do JSON viraria uma célula de fórmula. \u003b continua sendo JSON válido.
		JSON.stringify(e.data ?? {}).replace(/;/g, '\\u003b'),
	])
	return '﻿' + [head, ...rows].map((r) => r.map(csvField).join(',')).join('\r\n') + '\r\n'
}
