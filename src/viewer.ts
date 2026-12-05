/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Entrada da página do visualizador (`/apps/bimcde/viewer`). Este bundle só é carregado nessa
 * página: o `bimcde-main` não inclui three.js nem That Open.
 */
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { IfcEngine } from './viewer/engine/IfcEngine.ts'

import './viewer/viewer.scss'

interface ViewerState {
	project: string
	files: number[]
	assetBase: string
}

const root = document.getElementById('bimcde-viewer')
if (root) {
	const state = loadState<ViewerState>('bimcde', 'viewer')
	const engine = new IfcEngine({ assetBase: state.assetBase })
	root.dataset.state = 'loading'
	engine.init(root).then(() => {
		root.dataset.state = 'ready'
	}).catch((error: unknown) => {
		root.dataset.state = 'error'
		// o detalhe técnico fica no atributo (para suporte); a mensagem é a que o usuário lê
		root.dataset.error = error instanceof Error ? error.message : String(error)
		root.textContent = t('bimcde', 'The viewer could not be started. Reload the page or contact the administrator.')
		root.classList.add('bimcde-viewer--error')
	})
	window.addEventListener('pagehide', () => engine.dispose())
}
