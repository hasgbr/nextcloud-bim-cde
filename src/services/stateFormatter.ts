/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

import { t } from '@nextcloud/l10n'

/**
 * Estado e revisão de um contêiner como o servidor os guarda: neutros de idioma (ABNT PR 1015 §6.3).
 * O espelho em PHP é `OCA\BimCde\Workflow\StateFormatter`; os dois produzem o mesmo código.
 */
export type ContainerState = 'wip' | 'shared' | 'published' | 'archived'

export interface RevisionState {
	state: ContainerState
	sharedRev: number
	publishedRev: number
	wipVersion: number
	archivedRev: number
}

/** Letras em inglês: valem também quando o idioma ainda não traduz. */
const FALLBACK: Record<ContainerState, string> = { wip: 'W', shared: 'S', published: 'P', archived: 'A' }

const two = (n: number): string => String(n).padStart(2, '0')

/**
 * Letra do estado no idioma da interface (a chave sem tradução volta como está).
 *
 * @param state
 */
export function stateLetter(state: ContainerState): string {
	// as chaves são literais para a extração de strings
	const letter = {
		wip: t('bimcde', 'state-letter:wip'),
		shared: t('bimcde', 'state-letter:shared'),
		published: t('bimcde', 'state-letter:published'),
		archived: t('bimcde', 'state-letter:archived'),
	}[state]
	return letter.startsWith('state-letter:') ? FALLBACK[state] : letter
}

/**
 * Nome do estado no idioma da interface.
 *
 * @param state
 */
export function stateName(state: ContainerState): string {
	return {
		wip: t('bimcde', 'Work in progress'),
		shared: t('bimcde', 'Shared'),
		published: t('bimcde', 'Published'),
		archived: t('bimcde', 'Archived'),
	}[state]
}

/**
 * Código exibido: letra + revisão com 2 dígitos [+ "." + versão com 2 dígitos].
 *
 * @param s
 */
export function revisionCode(s: RevisionState): string {
	switch (s.state) {
		case 'wip':
			return s.wipVersion === 0
				? stateLetter('wip')
				: `${stateLetter('shared')}${two(s.sharedRev + 1)}.${two(s.wipVersion)}`
		case 'shared':
			return `${stateLetter('shared')}${two(s.sharedRev)}`
		case 'published':
			return `${stateLetter('published')}${two(s.publishedRev)}`
		default:
			return `${stateLetter('archived')}${two(s.archivedRev)}`
	}
}

/**
 * "C02 — Compartilhado": o código e o nome do estado.
 *
 * @param s
 */
export function revisionLabel(s: RevisionState): string {
	return `${revisionCode(s)} — ${stateName(s.state)}`
}
