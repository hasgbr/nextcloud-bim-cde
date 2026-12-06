/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Barra de estado do visualizador: etapa da carga (traduzida), progresso e a opção de recarregar
 * do IFC original. DOM puro (sem Vue) para não aumentar o bundle do visualizador.
 */
import type { LoadProgress, LoadResult } from '../engine/modelLoader.ts'

import { t } from '@nextcloud/l10n'

export interface StatusBarOptions {
	/** Chamado quando o usuário pede para ignorar o cache e converter de novo. */
	onReloadOriginal: () => void
}

export class StatusBar {
	private readonly el: HTMLElement
	private readonly text: HTMLElement
	private readonly bar: HTMLProgressElement
	private readonly reload: HTMLButtonElement

	constructor(parent: HTMLElement, options: StatusBarOptions) {
		this.el = document.createElement('div')
		this.el.className = 'bimcde-viewer__status'
		// `role=status` faz o leitor de tela anunciar as etapas sem roubar o foco
		this.el.setAttribute('role', 'status')
		this.el.setAttribute('aria-live', 'polite')
		this.el.hidden = true

		this.text = document.createElement('span')
		this.text.className = 'bimcde-viewer__status-text'
		this.bar = document.createElement('progress')
		this.bar.className = 'bimcde-viewer__status-bar'
		this.bar.max = 1
		this.reload = document.createElement('button')
		this.reload.type = 'button'
		this.reload.className = 'bimcde-viewer__status-reload'
		this.reload.textContent = t('bimcde', 'Reload from the original IFC')
		this.reload.hidden = true
		this.reload.addEventListener('click', options.onReloadOriginal)

		this.el.append(this.text, this.bar, this.reload)
		parent.append(this.el)
	}

	/**
	 * Mostra a etapa atual da carga.
	 *
	 * @param progress etapa e fração concluída
	 */
	progress(progress: LoadProgress): void {
		this.show()
		this.reload.hidden = true
		this.text.textContent = stageLabel(progress)
		if (progress.fraction === undefined) {
			this.bar.removeAttribute('value') // barra indeterminada
		} else {
			this.bar.value = progress.fraction
		}
		this.bar.hidden = false
	}

	/**
	 * Carga concluída: diz de onde o modelo veio e oferece recarregar do original.
	 *
	 * @param result resultado da carga
	 */
	done(result: LoadResult): void {
		this.show()
		this.bar.hidden = true
		const parts = [result.source === 'cache'
			? t('bimcde', 'Model ready (opened from the optimized cache).')
			: t('bimcde', 'Model ready (converted from the original IFC).')]
		if (result.cacheRejected) {
			parts.push(t('bimcde', 'The saved cache could not be used, so the model was converted again.'))
		}
		this.text.textContent = parts.join(' ')
		this.reload.hidden = result.source !== 'cache'
	}

	/** O modelo não pôde ser carregado. */
	failed(): void {
		this.show()
		this.bar.hidden = true
		this.reload.hidden = true
		this.text.textContent = t('bimcde', 'The model could not be loaded. You may not have access to it, or the file is not a valid IFC.')
		this.el.classList.add('bimcde-viewer__status--error')
	}

	private show(): void {
		this.el.hidden = false
		this.el.classList.remove('bimcde-viewer__status--error')
	}
}

/**
 * Texto da etapa (strings literais para a extração de traduções).
 *
 * @param progress etapa e fração concluída
 * @return texto traduzido
 */
export function stageLabel(progress: LoadProgress): string {
	const percent = progress.fraction === undefined ? '' : ` ${Math.round(progress.fraction * 100)}%`
	switch (progress.stage) {
		case 'download':
			return t('bimcde', 'Downloading the model…') + percent
		case 'convert':
			return t('bimcde', 'Converting the model…')
		case 'prepare':
			return t('bimcde', 'Preparing the model…') + percent
		case 'save':
			return t('bimcde', 'Saving the optimized model for the next time…')
	}
}
