/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * A própria conta na escolha de participantes.
 *
 * O autocompletar do núcleo (`core/autocomplete/get`) tira a conta de quem busca dos resultados
 * (o `UserPlugin` do Nextcloud 35 a descarta), então o gestor não acharia a si mesmo para entrar
 * numa equipe. O app acrescenta a própria conta pelo lado do cliente; o servidor valida a
 * participação como qualquer outra.
 */
import type { Principal } from '../types.ts'

import { t } from '@nextcloud/l10n'

/** Conta logada, como o `@nextcloud/auth` devolve. */
export interface CurrentUser {
	uid: string
	displayName: string | null
}

/**
 * A conta logada como opção de participante.
 *
 * @param me conta logada
 */
export function selfPrincipal(me: CurrentUser): Principal {
	return {
		type: 'user',
		id: me.uid,
		label: me.displayName || me.uid,
		subline: t('bimcde', 'You ({uid})', { uid: me.uid }),
	}
}

/**
 * A própria conta combina com o texto buscado (id ou nome, sem diferenciar maiúsculas)?
 *
 * @param me conta logada
 * @param search texto digitado
 */
export function selfMatches(me: CurrentUser, search: string): boolean {
	const q = search.trim().toLocaleLowerCase()
	if (q === '') {
		return false
	}
	return me.uid.toLocaleLowerCase().includes(q) || (me.displayName ?? '').toLocaleLowerCase().includes(q)
}

/**
 * Põe a própria conta no topo dos resultados quando ela combina com a busca e o núcleo não a trouxe.
 *
 * @param list resultados do autocompletar
 * @param search texto digitado
 * @param me conta logada (null fora de sessão)
 */
export function withSelf(list: Principal[], search: string, me: CurrentUser | null): Principal[] {
	if (me === null || !selfMatches(me, search) || list.some((p) => p.type === 'user' && p.id === me.uid)) {
		return list
	}
	return [selfPrincipal(me), ...list]
}
