/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna de nomenclatura e classificação (etapa 5.2): sessão + CSRF, sem API pública (D5).
 * Erros viram `ApiError` com a mensagem já traduzida pelo servidor.
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export type Charset = 'digits' | 'letters' | 'upper_alnum' | 'alnum'

export interface NamingField {
	key: string
	label_pt: string
	label_en: string
	required: boolean
	/** Lista fechada de códigos; vazia = vale o conjunto de caracteres. */
	codes: string[]
	charset: Charset
	min: number
	max: number
}

export interface NamingConvention {
	delimiter: '-' | '_'
	fields: NamingField[]
}

export interface NamingState {
	convention: NamingConvention
	custom: boolean
	classification_count: number
}

export interface NamingProblem {
	field: string | null
	kind: 'missing' | 'extra' | 'invalid' | 'empty_name'
	value: string | null
	message: string
}

export interface NamingResult {
	valid: boolean
	errors: NamingProblem[]
}

export interface ClassificationItem {
	code: string
	description: string
}

type Method = 'GET' | 'POST' | 'PUT'

/**
 *
 * @param method
 * @param id
 * @param path
 * @param body
 * @param params
 */
async function call<T>(method: Method, id: number, path: string, body?: unknown, params?: Record<string, unknown>): Promise<T> {
	const url = generateUrl(`/apps/bimcde/api/v1/projects/${id}${path}`)
	try {
		const res = await axios.request({ method, url, data: body, params, headers: { Accept: 'application/json' } })
		return res.data as T
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

export const namingApi = {
	state: (id: number) => call<NamingState>('GET', id, '/naming'),
	save: (id: number, c: NamingConvention) => call<{ convention: NamingConvention, custom: boolean }>('PUT', id, '/naming', c),
	validate: (id: number, filename: string) => call<NamingResult>('POST', id, '/naming/validate', { filename }),
	classifications: (id: number, q: string) => call<{ items: ClassificationItem[], total: number }>('GET', id, '/classifications', undefined, { q }),
	importClassifications: (id: number, csv: string) => call<{ imported: number }>('PUT', id, '/classifications', { csv }),
}

/**
 * Texto da lista de códigos como o usuário edita: um por linha ou separados por vírgula, espaço ou ponto e vírgula.
 *
 * @param text
 */
export function parseCodes(text: string): string[] {
	return [...new Set(text.split(/[\s,;]+/).map((c) => c.trim()).filter((c) => c !== ''))]
}

/**
 * Campo novo para o editor.
 *
 * @param n
 */
export function blankField(n: number): NamingField {
	return { key: `field_${n}`, label_pt: '', label_en: '', required: true, codes: [], charset: 'upper_alnum', min: 1, max: 8 }
}

/**
 * Pré-visualização de um nome que segue a convenção (um valor de exemplo por campo).
 *
 * @param c
 */
export function exampleName(c: NamingConvention): string {
	const sample = (f: NamingField): string => {
		if (f.codes.length > 0) {
			return f.codes[0]!
		}
		const ch = { digits: '0', letters: 'A', upper_alnum: 'Z', alnum: 'Z' }[f.charset]
		return ch.repeat(Math.max(1, f.min))
	}
	return c.fields.map(sample).join(c.delimiter) + '.ifc'
}
