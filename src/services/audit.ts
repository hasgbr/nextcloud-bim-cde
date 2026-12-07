/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna da trilha de auditoria encadeada e do relatório de participação (etapa 5.10):
 * sessão + CSRF, sem API pública (D5).
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

export interface AuditProblem {
	seq: number
	code: string
	message: string
}

export interface AuditVerification {
	ok: boolean
	entries: number
	/** Registros sem selo (inseridos fora do app). */
	unsealed: number
	/** Registros fora de qualquer cadeia conferível. */
	strays: number
	head: string | null
	problemCount: number
	problems: AuditProblem[]
}

/**
 * Confere a cadeia de selos da obra.
 *
 * @param id id da obra
 */
export async function verifyAudit(id: number): Promise<AuditVerification> {
	try {
		const res = await axios.get(generateUrl(`/apps/bimcde/api/v1/projects/${id}/audit/verify`), { headers: { Accept: 'application/json' } })
		return res.data as AuditVerification
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

export interface IntegrityProblem {
	code: string
	message: string
}

export type IntegrityResult = { checked: false } | {
	checked: true
	/** Instante da verificação (segundos Unix). */
	at: number
	full: boolean
	ok: boolean
	files: number
	hashed: number
	deferred: number
	/** A procura de arquivos órfãos parou no limite de nós (a ordem das equipes gira a cada dia). */
	incomplete: boolean
	problemCount: number
	problems: IntegrityProblem[]
}

/**
 * Resultado da última verificação de integridade dos arquivos (job diário ou `occ bimcde:integrity:verify`).
 *
 * @param id id da obra
 */
export async function getIntegrity(id: number): Promise<IntegrityResult> {
	try {
		const res = await axios.get(generateUrl(`/apps/bimcde/api/v1/projects/${id}/integrity`), { headers: { Accept: 'application/json' } })
		return res.data as IntegrityResult
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

/**
 * URL do download da trilha assinada (JSON).
 *
 * @param id id da obra
 */
export function auditExportUrl(id: number): string {
	return generateUrl(`/apps/bimcde/api/v1/projects/${id}/audit/export`)
}

/**
 * URL do relatório de participação de um membro.
 *
 * @param id id da obra
 * @param memberId id da participação
 * @param format formato do arquivo
 */
export function memberReportUrl(id: number, memberId: number, format: 'json' | 'csv'): string {
	return generateUrl(`/apps/bimcde/api/v1/projects/${id}/members/${memberId}/report`) + `?format=${format}`
}
