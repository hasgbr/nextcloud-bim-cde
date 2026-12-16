/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Cliente da API da configuração inicial assistida (Administração › CDE BIM). Só administradores do
 * Nextcloud; sessão + CSRF, sem API pública (D5).
 */
import axios from '@nextcloud/axios'
import { t } from '@nextcloud/l10n'
import { confirmPassword } from '@nextcloud/password-confirmation'
import { generateUrl } from '@nextcloud/router'
import { ApiError } from './api.ts'

import '@nextcloud/password-confirmation/style.css'

export type SetupState = 'ok' | 'todo' | 'attention' | 'info'

export interface SetupStatus {
	ready: boolean
	serviceAccount: {
		uid: string
		state: SetupState
		detail: string
		canCreate: boolean
		canAdopt: boolean
		/** a conta é de outra pessoa e nenhuma obra a usa: dá para criar e usar outra (plano B) */
		canUseAlternative: boolean
		/** uid padrão que já era de outra conta quando o app escolheu um alternativo */
		fallbackFrom: string | null
		/** dá para voltar a usar a conta `fallbackFrom` (nenhuma obra criada ainda) */
		canUseExisting: boolean
	}
	creators: { state: SetupState, groups: { id: string, name: string }[] }
	retention: { state: SetupState, values: Record<string, string>, recommended: string, writable: boolean }
}

export interface GroupOption {
	id: string
	name: string
}

/**
 * Chama uma rota e devolve o corpo JSON.
 *
 * @param method verbo HTTP
 * @param path caminho depois de `/apps/bimcde/api/v1/setup`
 * @param data corpo (ou parâmetros, em GET)
 */
async function call<T>(method: 'GET' | 'POST' | 'PUT', path: string, data: Record<string, unknown> = {}): Promise<T> {
	if (method !== 'GET') {
		// as rotas que alteram a configuração exigem a senha do administrador (PasswordConfirmationRequired)
		try {
			await confirmPassword()
		} catch {
			throw new ApiError(t('bimcde', 'Password confirmation was cancelled. Nothing was changed.'), 0)
		}
	}
	try {
		const res = await axios.request({
			method,
			url: generateUrl('/apps/bimcde/api/v1/setup' + path),
			params: method === 'GET' ? data : undefined,
			data: method === 'GET' ? undefined : data,
			headers: { Accept: 'application/json' },
		})
		return res.data as T
	} catch (e: unknown) {
		const err = e as { response?: { status?: number, data?: { message?: string } } }
		throw new ApiError(err.response?.data?.message ?? t('bimcde', 'The server could not be reached. Try again.'), err.response?.status ?? 0)
	}
}

export const setupApi = {
	status: () => call<SetupStatus>('GET', ''),
	/** Cria (se não existir) e protege a conta de serviço; `adopt` protege uma conta que já existe. */
	serviceAccount: (adopt: boolean) => call<SetupStatus>('POST', '/service-account', { adopt }),
	/** Plano B: cria, protege e passa a usar uma conta com uid livre, sem tocar na existente. */
	alternativeAccount: () => call<SetupStatus>('POST', '/service-account/alternative'),
	/** Volta do plano B: usa e protege a conta que já existia. */
	existingAccount: () => call<SetupStatus>('POST', '/service-account/existing'),
	creators: (groups: string[]) => call<SetupStatus>('PUT', '/creators', { groups }),
	retention: () => call<SetupStatus>('POST', '/retention'),
	groups: async (search: string) => (await call<{ groups: GroupOption[] }>('GET', '/groups', { search })).groups,
}
