/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna do fluxo de revisão (decisão A, etapa 5.3): sessão + CSRF, sem API pública (D5).
 * Erros viram `ApiError` com a mensagem já traduzida pelo servidor.
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export type ReviewStatus = 'freezing' | 'pending' | 'approving' | 'approved' | 'rejected' | 'cancelled' | 'failed'

export interface Review {
	id: number
	containerId: number
	status: ReviewStatus
	containerCode: string
	title: string | null
	teamCode: string
	teamName: string
	suitabilityCode: string | null
	/** Código da revisão de destino no idioma de quem lê (ex.: C02, S02). */
	targetCode: string
	sha256: string | null
	size: number | null
	submittedBy: string
	submittedAt: number
	decidedBy: string | null
	decidedAt: number | null
	comment: string | null
	error: string | null
	processing: boolean
	canApprove: boolean
	canReject: boolean
	canCancel: boolean
	canView: boolean
	/** O que impede a aprovação agora (só para quem decide), no idioma de quem lê. */
	blockers: string[]
	checklistResult: ChecklistResult | null
}

/** Uma verificação automática feita ao congelar o arquivo (neutra de idioma: a interface escolhe o texto pela chave). */
export interface AutoCheck {
	key: 'name' | 'metadata' | 'integrity' | 'ifc_schema' | string
	ok: boolean
	blocking: boolean
	found?: string[]
	allowed?: string[]
	readable?: boolean
	system?: string | null
	sha256?: string
	size?: number
}

export interface ChecklistResult {
	automatic?: AutoCheck[]
	manual?: Array<{ key: string, category: string, required: boolean, checked: boolean, text?: string }>
	changes?: string[]
}

export interface ChecklistItem {
	key: string
	category: string
	categoryLabel: string
	label: string
	required: boolean
	enabled: boolean
	custom: boolean
	text: string | null
}

export interface ChecklistConfig {
	ifcSchemas: string[]
	knownSchemas: string[]
	categories: Array<{ key: string, label: string }>
	items: ChecklistItem[]
}

export interface ChecklistInput {
	ifc_schemas: string[]
	items: Array<{ key: string, category?: string, required: boolean, enabled: boolean, text?: string }>
}

export interface ContainerItem {
	id: number
	containerId: string
	teamId: number
	state: 'wip' | 'shared' | 'published' | 'archived'
	code: string
	label: string
	title: string | null
}

export interface SuitabilityOption {
	code: string
	label: string
}

export interface SubmitInput {
	fileId: number
	suitability_code: string
	title?: string
	classification_code?: string
	description?: string
}

/** Decisões gravadas no histórico do contêiner (código neutro de idioma). */
export type Decision = 'submitted' | 'approved' | 'rejected' | 'cancelled' | 'withdrawn' | 'authorized' | 'accepted' | 'archived'

/** Uma linha da linha do tempo de um contêiner (somente leitura: o histórico é imutável). */
export interface HistoryRow {
	id: number
	decision: Decision | string
	/** Código da revisão no idioma de quem lê (ex.: C02, S02). */
	code: string
	revNumber: number
	versionNumber: number
	actor: string
	/** Nome de exibição; nulo se o usuário foi removido. */
	actorName: string | null
	at: number
	comment: string | null
	changes: string[]
	sha256: string | null
	size: number | null
	/** Arquivo que esta revisão abre (vigente ou cópia arquivada), se o usuário o enxerga. */
	fileId: number | null
}

export interface ContainerDetail {
	container: (ContainerItem & {
		suitabilityCode: string | null
		suitabilityLabel: string | null
		classificationCode: string | null
		description: string | null
		wipVersion: number
		sharedRev: number
		teamCode: string
		teamName: string
		wipFileId: number | null
		sharedFileId: number | null
		/** A última verificação de integridade achou problema neste contêiner (só para administradores). */
		integrityWarning?: boolean
	}) | null
	history: HistoryRow[]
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

export const reviewsApi = {
	list: (id: number, status: 'open' | 'all' = 'open') => call<{ items: Review[], allow_self_approval: boolean }>('GET', id, '/reviews', undefined, { status }),
	submit: (id: number, input: SubmitInput) => call<Review>('POST', id, '/reviews', input),
	approve: (id: number, reviewId: number, comment = '', checked: string[] = []) => call<Review>('POST', id, `/reviews/${reviewId}/approve`, { comment, checked }),
	checklist: (id: number) => call<ChecklistConfig>('GET', id, '/review-checklist'),
	saveChecklist: (id: number, input: ChecklistInput) => call<ChecklistConfig>('PUT', id, '/review-checklist', input),
	reject: (id: number, reviewId: number, reason: string, changes: string[]) => call<Review>('POST', id, `/reviews/${reviewId}/reject`, { reason, changes }),
	cancel: (id: number, reviewId: number) => call<Review>('POST', id, `/reviews/${reviewId}/cancel`),
	withdraw: (id: number, containerId: number) => call<ContainerItem>('POST', id, `/containers/${containerId}/withdraw`),
	containers: (id: number) => call<{ items: ContainerItem[] }>('GET', id, '/containers'),
	suitability: (id: number) => call<{ items: SuitabilityOption[] }>('GET', id, '/suitability'),
	setSelfApproval: (id: number, allow: boolean) => call<{ allow_self_approval: boolean }>('PUT', id, '/workflow', { allow_self_approval: allow }),
	/**
	 * Endereço para baixar o arquivo congelado (só a equipe dona).
	 *
	 * @param id
	 * @param reviewId
	 */
	contentUrl: (id: number, reviewId: number) => generateUrl(`/apps/bimcde/api/v1/projects/${id}/reviews/${reviewId}/content`),
}

/**
 * Detalhe e histórico do contêiner de um arquivo (aba CDE do Files); `container` é nulo se o arquivo
 * ainda não foi enviado para revisão.
 *
 * @param fileId arquivo do Nextcloud
 */
export async function containerOfFile(fileId: number): Promise<ContainerDetail> {
	try {
		const res = await axios.get(generateUrl(`/apps/bimcde/api/v1/files/${fileId}/container`), { headers: { Accept: 'application/json' } })
		return res.data as ContainerDetail
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

/**
 * Texto de uma decisão do histórico.
 *
 * @param d código da decisão
 */
export function decisionLabel(d: string): string {
	switch (d) {
		case 'submitted': return t('bimcde', 'Sent for review')
		case 'approved': return t('bimcde', 'Approved for sharing')
		case 'rejected': return t('bimcde', 'Rejected')
		case 'cancelled': return t('bimcde', 'Cancelled')
		case 'withdrawn': return t('bimcde', 'Taken back to work in progress')
		case 'authorized': return t('bimcde', 'Authorized')
		case 'accepted': return t('bimcde', 'Accepted')
		case 'archived': return t('bimcde', 'Archived')
		default: return d
	}
}

/**
 * Tamanho em unidades legíveis (base 1024).
 *
 * @param bytes tamanho em bytes
 */
export function sizeText(bytes: number): string {
	const units = ['B', 'KB', 'MB', 'GB']
	let v = bytes
	let i = 0
	while (v >= 1024 && i < units.length - 1) {
		v /= 1024
		i++
	}
	return `${i === 0 ? v : v.toFixed(1)} ${units[i]}`
}

/**
 * Texto do estado de um pedido.
 *
 * @param s estado do pedido
 */
export function reviewStatusLabel(s: ReviewStatus): string {
	switch (s) {
		case 'freezing': return t('bimcde', 'Freezing the file…')
		case 'pending': return t('bimcde', 'Waiting for the decision')
		case 'approving': return t('bimcde', 'Sharing…')
		case 'approved': return t('bimcde', 'Approved')
		case 'rejected': return t('bimcde', 'Rejected')
		case 'cancelled': return t('bimcde', 'Cancelled')
		case 'failed': return t('bimcde', 'Failed')
	}
}

/**
 * Converte o texto do campo "alterações requeridas" (uma por linha) na lista enviada ao servidor.
 *
 * @param text uma alteração por linha
 */
export function parseChanges(text: string): string[] {
	return text.split('\n').map((l) => l.trim()).filter((l) => l !== '')
}

/**
 * Texto de uma verificação automática (a chave é neutra de idioma; o texto vem daqui).
 *
 * @param c verificação
 */
export function autoCheckLabel(c: AutoCheck): string {
	switch (c.key) {
		case 'name': return t('bimcde', 'The file name follows the naming convention')
		case 'metadata': return t('bimcde', 'The required metadata is present')
		case 'integrity': return t('bimcde', 'Size and checksum recorded')
		case 'ifc_schema': return c.readable === false
			? t('bimcde', 'IFC schema: the header could not be read')
			: t('bimcde', 'IFC schema: {schema}', { schema: (c.found ?? []).join(', ') })
		default: return c.key
	}
}
