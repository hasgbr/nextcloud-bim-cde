/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna de troca de metadados (etapa 5.9): sessão + CSRF, sem API pública (D5). Erros viram
 * `ApiError` com a mensagem já traduzida pelo servidor.
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export interface MetadataChange {
	field: 'title' | 'description' | 'suitability' | 'classification'
	from: string
	to: string
}

export interface MetadataRow {
	line: number
	action: 'update' | 'unchanged' | 'error'
	containerId: string
	changes: MetadataChange[]
	messages: string[]
}

export interface MetadataReport {
	dryRun: boolean
	applied: boolean
	changed: number
	unchanged: number
	errors: number
	rows: MetadataRow[]
}

export const metadataApi = {
	/**
	 * @param id obra
	 * @param format formato do arquivo
	 * @param content texto do CSV, ou o XLSX em base64
	 * @param dryRun só simular
	 */
	async import(id: number, format: 'csv' | 'xlsx', content: string, dryRun: boolean): Promise<MetadataReport> {
		try {
			const res = await axios.post(generateUrl(`/apps/bimcde/api/v1/projects/${id}/metadata/import`), { format, content, dryRun }, { headers: { Accept: 'application/json' } })
			return res.data as MetadataReport
		} catch (e: unknown) {
			const err = e as { response?: { status?: number, data?: { message?: string } } }
			throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
		}
	},
}

/**
 * Endereço da exportação (baixada pela sessão com `downloadFile`).
 *
 * @param id obra
 * @param format formato do arquivo
 */
export function metadataExportUrl(id: number, format: 'csv' | 'xlsx'): string {
	return generateUrl(`/apps/bimcde/api/v1/projects/${id}/metadata/export`) + `?format=${format}`
}

/**
 * Nome do campo de metadado.
 *
 * @param f campo
 */
export function fieldLabel(f: MetadataChange['field']): string {
	switch (f) {
		case 'title': return t('bimcde', 'Title')
		case 'description': return t('bimcde', 'Description')
		case 'suitability': return t('bimcde', 'Suitability code')
		case 'classification': return t('bimcde', 'Classification')
	}
}
