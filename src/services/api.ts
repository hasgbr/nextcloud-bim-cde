/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API interna (OCS, `/ocs/v2.php/apps/bimcde/api/v1`). Não é API pública (D5).
 *
 * O `@nextcloud/axios` envia o token CSRF da sessão; o cabeçalho `OCS-APIRequest` é obrigatório.
 * Erros viram `ApiError` com a mensagem já traduzida pelo servidor.
 */
import type { Access, AuditPage, FileContext, Member, ModelFile, Permissions, Principal, Project, Role, Team, TrashPage } from '../types.ts'

import { getCurrentUser } from '@nextcloud/auth'
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { generateOcsUrl } from '@nextcloud/router'
import { withSelf } from './principals.ts'

/** Erro da API, com o status HTTP e a mensagem do servidor (no idioma do usuário). */
export class ApiError extends Error {
	constructor(
		message: string,
		public readonly status: number,
	) {
		super(message)
		this.name = 'ApiError'
	}
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'

/**
 * Chama uma rota da API e devolve `ocs.data`.
 *
 * @param method verbo HTTP
 * @param path caminho depois de `/api/v1` (ex.: `/projects`)
 * @param params parâmetros (query em GET/DELETE, corpo JSON nos demais)
 */
async function call<T>(method: Method, path: string, params: Record<string, unknown> = {}): Promise<T> {
	const url = generateOcsUrl('apps/bimcde/api/v1' + path)
	const query = method === 'GET' || method === 'DELETE'
	try {
		const res = await axios.request({
			method,
			url,
			params: query ? params : undefined,
			data: query ? undefined : params,
			headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
		})
		return res.data.ocs.data as T
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { ocs?: { data?: { message?: string } } } } }
		const status = err.response?.status ?? 0
		const message = err.response?.data?.ocs?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.')
		throw new ApiError(message, status)
	}
}

export const api = {
	projects: () => call<Project[]>('GET', '/projects'),
	project: (id: number) => call<Project>('GET', `/projects/${id}`),
	createProject: (p: { code: string, name: string, template: string, description?: string }) => call<Project>('POST', '/projects', p),
	updateProject: (id: number, p: { name?: string, description?: string }) => call<Project>('PATCH', `/projects/${id}`, p),
	teams: (id: number) => call<Team[]>('GET', `/projects/${id}/teams`),
	addTeam: (id: number, t: { code: string, name: string, organization?: string }) => call<Team>('POST', `/projects/${id}/teams`, t),
	members: (id: number, all = false) => call<Member[]>('GET', `/projects/${id}/members`, all ? { all: 1 } : {}),
	addMember: (id: number, m: { principalType: 'user' | 'group', principalId: string, role: Role, teamId?: number | null }) => call<Member>('POST', `/projects/${id}/members`, m),
	endMember: (id: number, memberId: number, reason: string) => call<Member>('DELETE', `/projects/${id}/members/${memberId}`, { reason }),
	access: (id: number, path: string, user?: string) => call<Access>('GET', `/projects/${id}/access`, user ? { path, user } : { path }),
	audit: (id: number, limit: number, offset: number) => call<AuditPage>('GET', `/projects/${id}/audit`, { limit, offset }),
	trash: (id: number, limit: number, offset: number, team?: string) => call<TrashPage>('GET', `/projects/${id}/trash`, team ? { limit, offset, team } : { limit, offset }),
	restoreTrash: (id: number, item: { trashName: string, fileId: number }) => call<{ queued: boolean }>('POST', `/projects/${id}/trash`, item),
	models: (project: string) => call<ModelFile[]>('GET', '/models', { project }),
	fileContext: (fileId: number) => call<FileContext>('GET', `/files/${fileId}/context`),
	permissions: (id: number) => call<Permissions>('GET', `/projects/${id}/permissions`),
	setAreaPermission: (id: number, p: { role: string, area: string, level: string, confirmed: boolean }) => call<Permissions>('PUT', `/projects/${id}/permissions`, p),
	setRule: (id: number, r: { subject: string, path: string, permissions: string }) => call<Permissions>('PUT', `/projects/${id}/rules`, r),
	removeRule: (id: number, r: { subject: string, path: string }) => call<Permissions>('DELETE', `/projects/${id}/rules`, r),
}

/**
 * Busca usuários e grupos pela API de autocompletar do núcleo (a mesma do compartilhamento),
 * que respeita as restrições de descoberta configuradas pelo administrador.
 *
 * @param search texto digitado
 */
export async function searchPrincipals(search: string): Promise<Principal[]> {
	if (search.trim() === '') {
		return []
	}
	const res = await axios.get(generateOcsUrl('core/autocomplete/get'), {
		params: { search, itemType: 'bimcde', itemId: '', shareTypes: [0, 1], limit: 10 },
		headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' },
	})
	const list = (res.data?.ocs?.data ?? []) as { id: string, label: string, source: string, subline?: string, shareWithDisplayNameUnique?: string }[]
	const found: Principal[] = list
		.filter((r) => r.source === 'users' || r.source === 'groups')
		// grupos gerenciados pelo app não podem participar (o servidor recusa)
		.filter((r) => !(r.source === 'groups' && r.id.startsWith('bimcde-')))
		.map((r) => ({
			type: r.source === 'groups' ? 'group' : 'user',
			id: r.id,
			label: r.label,
			subline: r.source === 'groups' ? t('bimcde', 'Group') : (r.shareWithDisplayNameUnique ?? r.subline ?? r.id),
		}))
	// o núcleo nunca devolve a conta de quem busca; sem isto o gestor não se acharia
	return withSelf(found, search, getCurrentUser())
}

/**
 * Baixa um arquivo de uma rota da API interna. O link direto não serve: as rotas exigem o token CSRF, que
 * só o `axios` do Nextcloud envia, e um `<a href>` receberia 412. O nome vem do `Content-Disposition`.
 *
 * @param url endereço da rota (já com `generateUrl`)
 * @param fallbackName nome usado se o servidor não informar um
 */
export async function downloadFile(url: string, fallbackName: string): Promise<void> {
	let res
	try {
		res = await axios.get(url, { responseType: 'blob' })
	} catch (e: unknown) {
		const err = e as { response?: { status?: number } }
		throw new ApiError(t('bimcde', 'The file could not be downloaded.'), err.response?.status ?? 0)
	}
	const header = String(res.headers?.['content-disposition'] ?? '')
	const name = /filename\*=UTF-8''([^;]+)/i.exec(header)?.[1] ?? /filename="?([^";]+)"?/i.exec(header)?.[1]
	const href = URL.createObjectURL(res.data as Blob)
	const a = document.createElement('a')
	a.href = href
	a.download = name ? decodeURIComponent(name) : fallbackName
	document.body.appendChild(a)
	a.click()
	a.remove()
	URL.revokeObjectURL(href)
}
