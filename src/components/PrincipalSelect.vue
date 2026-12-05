<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSelectUsers
		:modelValue="selected"
		:options="options"
		:loading="loading"
		:inputLabel="label"
		:placeholder="t('bimcde', 'Search accounts or groups')"
		@search="onSearch"
		@update:modelValue="onSelect" />
</template>

<script setup lang="ts">
/**
 * Escolha de uma conta ou grupo do Nextcloud (busca pela API de autocompletar do núcleo).
 * Emite `{ type, id, label }` ou null.
 */
import type { Principal } from '../types.ts'

import { mdiAccountGroup } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcSelectUsers from '@nextcloud/vue/components/NcSelectUsers'
import { searchPrincipals } from '../services/api.ts'

interface Option {
	id: string
	displayName: string
	subname?: string
	user?: string
	isNoUser?: boolean
	iconSvg?: string
	iconName?: string
	principal: Principal
}

const model = defineModel<Principal | null>({ default: null })
defineProps<{ label: string }>()

const options = ref<Option[]>([])
const loading = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined

const groupIcon = `<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="${mdiAccountGroup}"/></svg>`

const selected = computed(() => model.value ? toOption(model.value) : undefined)

/**
 * Opção do NcSelectUsers para uma conta ou grupo.
 *
 * @param p conta ou grupo
 */
function toOption(p: Principal): Option {
	return p.type === 'group'
		? { id: 'group:' + p.id, displayName: p.label, subname: p.subline, isNoUser: true, iconSvg: groupIcon, iconName: t('bimcde', 'Group'), principal: p }
		: { id: 'user:' + p.id, displayName: p.label, subname: p.subline, user: p.id, principal: p }
}

/**
 * Busca com atraso, para não chamar o servidor a cada tecla.
 *
 * @param search texto digitado
 */
function onSearch(search: string): void {
	clearTimeout(timer)
	timer = setTimeout(async () => {
		loading.value = true
		try {
			options.value = (await searchPrincipals(search)).map(toOption)
		} catch {
			options.value = []
		} finally {
			loading.value = false
		}
	}, 300)
}

/**
 * Seleção feita (ou limpa) pelo usuário.
 *
 * @param value opção escolhida
 */
function onSelect(value: unknown): void {
	const opt = Array.isArray(value) ? value[0] : value
	model.value = opt ? (opt as Option).principal : null
}
</script>
