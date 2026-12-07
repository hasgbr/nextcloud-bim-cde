/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna de arquivamento, retenção e encerramento da obra (etapa 5.6): sessão + CSRF,
 * sem API pública (D5). Erros viram `ApiError` com a mensagem já traduzida pelo servidor.
 */
import type { ContainerItem } from './reviews.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export type RetentionStatus = 'ok' | 'expiring' | 'expired'

export interface RetentionItem {
	id: number
	containerId: string
	title: string | null
	teamCode: string | null
	/** Segundos desde 1970. */
	archivedAt: number
	expiresAt: number | null
	status: RetentionStatus
}

export interface Retention {
	years: number
	warnDays: number
	expiring: number
	expired: number
	items: RetentionItem[]
}

export interface Closure {
	canClose: boolean
	closed: boolean
	blockers: string[]
	counts: Record<string, number>
	closure: {
		closed_at: number
		closed_by: string
		reason: string | null
		shares: boolean
		wip: boolean
		report: number | boolean | null
	} | null
	/** Só na resposta de `close`. */
	warnings?: string[]
	complete?: boolean
}

type Method = 'GET' | 'POST' | 'PUT'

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

export const archiveApi = {
	archive: (id: number, containerId: number, reason: string) => call<ContainerItem>('POST', id, `/containers/${containerId}/archive`, { reason }),
	retention: (id: number) => call<Retention>('GET', id, '/retention'),
	setRetention: (id: number, years: number) => call<Retention>('PUT', id, '/retention', { years }),
	closure: (id: number) => call<Closure>('GET', id, '/closure'),
	close: (id: number, reason: string) => call<Closure>('POST', id, '/close', { reason }),
}

/**
 * Texto da situação de um prazo de retenção.
 *
 * @param s situação
 */
export function retentionLabel(s: RetentionStatus): string {
	switch (s) {
		case 'expired': return t('bimcde', 'Expired')
		case 'expiring': return t('bimcde', 'Expires soon')
		case 'ok': return t('bimcde', 'Within the period')
	}
}

/**
 * Data (aaaa-mm-dd) a partir de segundos desde 1970, ou o traço quando não há.
 *
 * @param ts segundos desde 1970
 */
export function dateOf(ts: number | null): string {
	return ts === null ? '—' : new Date(ts * 1000).toISOString().slice(0, 10)
}
