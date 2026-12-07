/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna do plano de entregas (etapa 5.8): sessão + CSRF, sem API pública (D5). Erros viram
 * `ApiError` com a mensagem já traduzida pelo servidor.
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export type DeliverableStatus = 'delivered' | 'overdue' | 'pending'
export type TargetState = 'shared' | 'published'

export interface Deliverable {
	id: number
	teamId: number
	teamCode: string
	containerId: string
	title: string
	milestone: string | null
	/** `AAAA-MM-DD`. */
	dueDate: string | null
	responsible: string | null
	targetState: TargetState
	status: DeliverableStatus
	deliveredAt: string | null
	/** Entregue depois da data prevista. */
	late: boolean
}

export interface Counts {
	total: number
	delivered: number
	late: number
	overdue: number
	pending: number
}

export interface PlanTeam {
	id: number
	code: string
	name: string
	canEdit: boolean
}

export interface Plan {
	items: Deliverable[]
	indicators: {
		total: Counts
		byMilestone: Array<Counts & { milestone: string | null }>
		byTeam: Array<Counts & { team: string }>
	}
	teams: PlanTeam[]
	canEdit: boolean
	canSeeAll: boolean
	today: string
}

export interface DeliverableInput {
	containerId: string
	title: string
	teamId: number
	milestone: string
	dueDate: string
	responsible: string
	targetState: TargetState
}

export interface ImportRow {
	line: number
	action: 'create' | 'update' | 'unchanged' | 'error'
	containerId: string
	targetState: string
	messages: string[]
}

export interface ImportReport {
	dryRun: boolean
	applied: boolean
	created: number
	updated: number
	unchanged: number
	errors: number
	rows: ImportRow[]
}

type Method = 'GET' | 'POST' | 'PUT' | 'DELETE'

/**
 * @param method
 * @param id
 * @param path
 * @param body
 */
async function call<T>(method: Method, id: number, path: string, body?: unknown): Promise<T> {
	const url = generateUrl(`/apps/bimcde/api/v1/projects/${id}${path}`)
	try {
		const res = await axios.request({ method, url, data: body, headers: { Accept: 'application/json' } })
		return res.data as T
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

export const deliverablesApi = {
	plan: (id: number) => call<Plan>('GET', id, '/deliverables'),
	create: (id: number, input: DeliverableInput) => call<unknown>('POST', id, '/deliverables', input),
	update: (id: number, deliverableId: number, input: DeliverableInput) => call<unknown>('PUT', id, `/deliverables/${deliverableId}`, input),
	remove: (id: number, deliverableId: number) => call<unknown>('DELETE', id, `/deliverables/${deliverableId}`),
	import: (id: number, format: 'csv' | 'xlsx', content: string, dryRun: boolean) => call<ImportReport>('POST', id, '/deliverables/import', { format, content, dryRun }),
}

/**
 * Endereço da exportação (download pelo navegador, com a sessão).
 *
 * @param id obra
 * @param format formato do arquivo
 * @param team código da equipe (TIDP); vazio para o plano inteiro (MIDP)
 */
export function exportUrl(id: number, format: 'csv' | 'xlsx', team: string): string {
	const query = `?format=${format}${team !== '' ? `&team=${encodeURIComponent(team)}` : ''}`
	return generateUrl(`/apps/bimcde/api/v1/projects/${id}/deliverables/export`) + query
}

/**
 * Bytes de um arquivo em base64 (o XLSX vai assim no corpo JSON).
 *
 * @param buffer conteúdo do arquivo
 */
export function toBase64(buffer: ArrayBuffer): string {
	const bytes = new Uint8Array(buffer)
	let binary = ''
	for (let i = 0; i < bytes.length; i += 0x8000) {
		binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
	}
	return btoa(binary)
}

/**
 * Texto da situação de um entregável.
 *
 * @param s situação
 */
export function statusLabel(s: DeliverableStatus): string {
	switch (s) {
		case 'delivered': return t('bimcde', 'Delivered')
		case 'overdue': return t('bimcde', 'Overdue')
		case 'pending': return t('bimcde', 'Pending')
	}
}

/**
 * Nome do estado-alvo.
 *
 * @param s estado
 */
export function targetLabel(s: TargetState): string {
	return s === 'published' ? t('bimcde', 'Published') : t('bimcde', 'Shared')
}

/**
 * Texto do que a importação faria numa linha.
 *
 * @param a ação
 */
export function actionLabel(a: ImportRow['action']): string {
	switch (a) {
		case 'create': return t('bimcde', 'Will be created')
		case 'update': return t('bimcde', 'Will be updated')
		case 'unchanged': return t('bimcde', 'No change')
		case 'error': return t('bimcde', 'Error')
	}
}
