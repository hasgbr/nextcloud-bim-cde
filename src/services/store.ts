/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Estado compartilhado da SPA: a lista de obras do usuário (navegação lateral e página inicial)
 * e a configuração da página. Reativo simples; não precisa de Pinia nesta etapa.
 */
import type { PageConfig, Project } from '../types.ts'

import { loadState } from '@nextcloud/initial-state'
import { reactive } from 'vue'
import { api } from './api.ts'

export const store = reactive({
	projects: [] as Project[],
	loading: false,
	loaded: false,
	error: '' as string,
})

/** Configuração entregue pelo servidor na página (PageController). */
export function pageConfig(): PageConfig {
	return loadState<PageConfig>('bimcde', 'config', { canCreate: false, templates: [] })
}

/** Recarrega a lista de obras do usuário. */
export async function loadProjects(): Promise<void> {
	store.loading = true
	store.error = ''
	try {
		store.projects = await api.projects()
		store.loaded = true
	} catch (e: unknown) {
		store.error = (e as Error).message
	} finally {
		store.loading = false
	}
}

/**
 * Substitui (ou acrescenta) uma obra na lista, mantendo a ordem por código.
 *
 * @param p obra atualizada
 */
export function upsertProject(p: Project): void {
	const i = store.projects.findIndex((x) => x.id === p.id)
	if (i >= 0) {
		store.projects.splice(i, 1, p)
	} else {
		store.projects.push(p)
		store.projects.sort((a, b) => a.code.localeCompare(b.code))
	}
}
