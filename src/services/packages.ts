/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna dos pacotes de entrega (decisão B, etapa 5.5): sessão + CSRF, sem API pública (D5).
 * Erros viram `ApiError` com a mensagem já traduzida pelo servidor.
 */
import type { ContainerItem } from './reviews.ts'

import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export type PackageStatus = 'draft' | 'submitted' | 'authorized' | 'accepting' | 'accepted' | 'rejected'

export interface PackageItemRow {
	id: number
	containerId: number
	containerName: string | null
	title: string | null
	teamCode: string | null
	revNumber: number | null
	/** Revisão compartilhada congelada no pacote, no idioma de quem lê (ex.: C02, S02). */
	revCode: string | null
	sha256: string | null
	size: number | null
	publishedRev: number | null
	publishedCode: string | null
}

export interface PackageActions {
	edit: boolean
	submit: boolean
	delete: boolean
	authorize: boolean
	accept: boolean
	reject: boolean
	report: boolean
}

export interface DeliveryPackage {
	id: number
	title: string
	milestone: string | null
	status: PackageStatus
	createdBy: string
	createdByName: string | null
	createdAt: number
	submittedAt: number | null
	authorizedBy: string | null
	authorizedByName: string | null
	authorizedAt: number | null
	authorizeComment: string | null
	decidedBy: string | null
	decidedByName: string | null
	decidedAt: number | null
	decisionComment: string | null
	/** Em que etapa o pacote foi rejeitado (`submitted` ou `authorized`). */
	rejectStage: string | null
	error: string | null
	items: PackageItemRow[]
	actions: PackageActions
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

export const packagesApi = {
	list: (id: number) => call<{ items: DeliveryPackage[], candidates: ContainerItem[] }>('GET', id, '/packages'),
	create: (id: number, title: string, milestone: string, containerIds: number[]) => call<DeliveryPackage>('POST', id, '/packages', { title, milestone, containerIds }),
	update: (id: number, packageId: number, title: string, milestone: string, containerIds: number[]) => call<DeliveryPackage>('PUT', id, `/packages/${packageId}`, { title, milestone, containerIds }),
	remove: (id: number, packageId: number) => call<unknown>('DELETE', id, `/packages/${packageId}`),
	submit: (id: number, packageId: number) => call<DeliveryPackage>('POST', id, `/packages/${packageId}/submit`),
	authorize: (id: number, packageId: number, comment = '') => call<DeliveryPackage>('POST', id, `/packages/${packageId}/authorize`, { comment }),
	reject: (id: number, packageId: number, reason: string) => call<DeliveryPackage>('POST', id, `/packages/${packageId}/reject`, { reason }),
	accept: (id: number, packageId: number, comment = '') => call<DeliveryPackage>('POST', id, `/packages/${packageId}/accept`, { comment }),
	/**
	 * Endereço do relatório do pacote (PDF).
	 *
	 * @param id
	 * @param packageId
	 */
	transmittalUrl: (id: number, packageId: number) => generateUrl(`/apps/bimcde/api/v1/projects/${id}/packages/${packageId}/transmittal`),
}

/**
 * Texto do estado de um pacote.
 *
 * @param s estado do pacote
 */
export function packageStatusLabel(s: PackageStatus): string {
	switch (s) {
		case 'draft': return t('bimcde', 'Draft')
		case 'submitted': return t('bimcde', 'Waiting for authorization')
		case 'authorized': return t('bimcde', 'Authorized, waiting for acceptance')
		case 'accepting': return t('bimcde', 'Being published')
		case 'accepted': return t('bimcde', 'Accepted and published')
		case 'rejected': return t('bimcde', 'Rejected')
	}
}

/**
 * Um pacote em `accepting` está sendo publicado em segundo plano: a tela o acompanha até terminar.
 *
 * @param items pacotes da lista
 */
export function hasProcessing(items: DeliveryPackage[]): boolean {
	return items.some((p) => p.status === 'accepting')
}
