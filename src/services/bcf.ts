/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna de apontamentos (formato BCF-API 3.0, só sessão + CSRF; D5).
 * Não é API pública: o formato imita a BCF para facilitar o import/export, mas só a interface do
 * app a usa. Erros viram `ApiError` com a mensagem já traduzida pelo servidor.
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export interface TopicFile {
	file_id: number | null
	visible: boolean
	filename?: string
}

export interface Topic {
	guid: string
	server_assigned_id: string
	topic_type: string | null
	topic_status: string | null
	title: string
	priority: string | null
	labels: string[]
	creation_date: string
	creation_author: string
	modified_date?: string
	modified_author: string | null
	assigned_to: string | null
	stage: string | null
	description: string | null
	due_date: string | null
	files?: TopicFile[]
	related_topics?: { related_topic_guid: string }[]
	authorization?: { topic_actions: string[] }
}

export interface TopicComment {
	guid: string
	topic_guid: string
	date: string
	author: string
	comment: string
	viewpoint_guid: string | null
	modified_date: string | null
	modified_author: string | null
	authorization?: { comment_actions: string[] }
}

export interface TopicEvent {
	topic_guid: string
	date: string
	author: string
	type: string
	value: unknown
}

export interface IssueViewpoint {
	guid: string
	kind: '3d' | 'pdf'
	author: string
	creation_date: string
	snapshot?: { snapshot_type: string }
	/** Câmera e componentes no formato BCF-API 3.0 (só nos pontos de vista 3D). */
	[key: string]: unknown
}

export interface Extensions {
	topic_type: string[]
	topic_status: string[]
	priority: string[]
	topic_label: string[]
	stage: string[]
}

/** Campos editáveis de um apontamento (corpo do POST/PUT). */
export type TopicInput = Partial<Pick<Topic, 'title' | 'description' | 'topic_type' | 'topic_status' | 'priority' | 'assigned_to' | 'due_date' | 'labels' | 'stage'>> & {
	/** Arquivos (modelos IFC, PDFs) a que o apontamento se refere. */
	files?: Array<{ file_id: number }>
	/** Documentos a que o apontamento se refere (um PDF marcado, por exemplo). */
	document_references?: Array<{ file_id: number, description?: string }>
}

export interface TopicFilters {
	status?: string
	assignee?: string
	type?: string
	priority?: string
	label?: string
}

/**
 * Texto OData entre aspas simples (aspas internas dobradas).
 *
 * @param v
 */
function quote(v: string): string {
	return `'${v.replace(/'/g, "''")}'`
}

/**
 * Monta o `$filter` do subconjunto OData aceito pelo servidor.
 *
 * @param f filtros escolhidos na interface
 * @return o texto do filtro ou `undefined` quando não há filtro
 */
export function buildFilter(f: TopicFilters): string | undefined {
	const parts: string[] = []
	if (f.status) {
		parts.push(`topic_status eq ${quote(f.status)}`)
	}
	if (f.type) {
		parts.push(`topic_type eq ${quote(f.type)}`)
	}
	if (f.priority) {
		parts.push(`priority eq ${quote(f.priority)}`)
	}
	if (f.assignee) {
		parts.push(`assigned_to eq ${quote(f.assignee)}`)
	}
	if (f.label) {
		parts.push(`labels/any(l:l eq ${quote(f.label)})`)
	}
	return parts.length > 0 ? parts.join(' and ') : undefined
}

/**
 * `YYYY-MM-DD` (campo de data) → data RFC 3339 enviada ao servidor; vazio → null.
 *
 * @param day
 */
export function dateToApi(day: string): string | null {
	return /^\d{4}-\d{2}-\d{2}$/.test(day) ? `${day}T00:00:00Z` : null
}

/**
 * Data RFC 3339 do servidor → `YYYY-MM-DD` para o campo de data.
 *
 * @param iso
 */
export function dateFromApi(iso: string | null | undefined): string {
	return iso ? iso.slice(0, 10) : ''
}

type Method = 'GET' | 'POST' | 'PUT' | 'DELETE'

/**
 *
 * @param method
 * @param code
 * @param path
 * @param body
 * @param params
 */
async function call<T>(method: Method, code: string, path: string, body?: unknown, params?: Record<string, unknown>): Promise<T> {
	const url = generateUrl(`/apps/bimcde/bcf/3.0/projects/${encodeURIComponent(code)}${path}`)
	try {
		const res = await axios.request({ method, url, data: body, params, headers: { Accept: 'application/json' } })
		return res.data as T
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

/**
 * Baixa os apontamentos (os do filtro) como `.bcfzip` pela rota de exportação: o navegador recebe o
 * arquivo pelo cliente do app (com o token CSRF), não por um link.
 *
 * @param code código da obra
 * @param version versão do BCF-XML (`3.0` ou `2.1`)
 * @param filters mesmos filtros da lista
 */
async function exportZip(code: string, version: '3.0' | '2.1', filters: TopicFilters = {}): Promise<void> {
	const url = generateUrl(`/apps/bimcde/bcf/export/${encodeURIComponent(code)}`)
	let res
	try {
		res = await axios.get(url, { params: { version, $filter: buildFilter(filters) }, responseType: 'blob' })
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: Blob } }
		let message = t('bimcde', 'The server could not be reached. Try again.')
		try {
			message = (JSON.parse(await (err.response?.data?.text() ?? Promise.resolve('{}'))) as { message?: string }).message ?? message
		} catch {
			// corpo que não é JSON: fica a mensagem genérica
		}
		throw new ApiError(message, err.response?.status ?? 0)
	}
	const name = /filename="([^"]+)"/.exec(String(res.headers['content-disposition'] ?? ''))?.[1] ?? `${code}-issues-${version}.bcfzip`
	const href = URL.createObjectURL(res.data as Blob)
	const link = document.createElement('a')
	link.href = href
	link.download = name
	document.body.append(link)
	link.click()
	link.remove()
	setTimeout(() => URL.revokeObjectURL(href), 10_000)
}

/** Relatório devolvido pela importação de um `.bcfzip`. */
export interface ImportReport {
	version: string
	policy: ImportPolicy
	counts: { topics: number, created: number, duplicated: number, updated: number, skipped: number, denied: number, failed: number, comments: number, viewpoints: number }
	topics: { guid: string, title: string, result: 'created' | 'duplicated' | 'updated' | 'skipped' | 'denied' | 'failed', notes?: string[] }[]
	warnings: string[]
}

/** O que fazer com um apontamento do arquivo cujo GUID já existe na obra. */
export type ImportPolicy = 'skip' | 'overwrite' | 'duplicate'

/**
 * Envia um `.bcfzip` para importação.
 *
 * @param code código da obra
 * @param file o arquivo escolhido
 * @param policy o que fazer com GUIDs que já existem
 */
async function importZip(code: string, file: File, policy: ImportPolicy): Promise<ImportReport> {
	const form = new FormData()
	form.append('file', file)
	form.append('policy', policy)
	try {
		const res = await axios.post(generateUrl(`/apps/bimcde/bcf/import/${encodeURIComponent(code)}`), form, { headers: { Accept: 'application/json' } })
		return res.data as ImportReport
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

export const bcf = {
	exportZip,
	importZip,
	extensions: (code: string) => call<Extensions>('GET', code, '/extensions'),
	topics: (code: string, filters: TopicFilters = {}) => call<Topic[]>('GET', code, '/topics', undefined, {
		$filter: buildFilter(filters),
		$top: 500,
		includeAuthorization: true,
	}),
	topic: (code: string, guid: string) => call<Topic>('GET', code, `/topics/${guid}`, undefined, { includeAuthorization: true }),
	createTopic: (code: string, input: TopicInput) => call<Topic>('POST', code, '/topics', input),
	updateTopic: (code: string, guid: string, input: TopicInput) => call<Topic>('PUT', code, `/topics/${guid}`, input),
	deleteTopic: (code: string, guid: string) => call<void>('DELETE', code, `/topics/${guid}`),
	events: (code: string, guid: string) => call<TopicEvent[]>('GET', code, `/topics/${guid}/events`),
	comments: (code: string, guid: string) => call<TopicComment[]>('GET', code, `/topics/${guid}/comments`, undefined, { includeAuthorization: true }),
	addComment: (code: string, guid: string, comment: string) => call<TopicComment>('POST', code, `/topics/${guid}/comments`, { comment }),
	updateComment: (code: string, guid: string, commentGuid: string, comment: string) => call<TopicComment>('PUT', code, `/topics/${guid}/comments/${commentGuid}`, { comment }),
	deleteComment: (code: string, guid: string, commentGuid: string) => call<void>('DELETE', code, `/topics/${guid}/comments/${commentGuid}`),
	viewpoints: (code: string, guid: string) => call<IssueViewpoint[]>('GET', code, `/topics/${guid}/viewpoints`),
	viewpoint: (code: string, guid: string, viewpointGuid: string) => call<IssueViewpoint>('GET', code, `/topics/${guid}/viewpoints/${viewpointGuid}`),
	createViewpoint: (code: string, guid: string, body: object) => call<IssueViewpoint>('POST', code, `/topics/${guid}/viewpoints`, body),
	snapshotUrl: (code: string, guid: string, viewpointGuid: string) => generateUrl(`/apps/bimcde/bcf/3.0/projects/${encodeURIComponent(code)}/topics/${encodeURIComponent(guid)}/viewpoints/${encodeURIComponent(viewpointGuid)}/snapshot`),
}
