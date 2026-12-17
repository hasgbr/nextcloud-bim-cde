<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<form class="bimcde-form" @submit.prevent="submit">
		<PrincipalSelect v-model="principal" :label="t('bimcde', 'Account or group')" />
		<NcButton
			v-if="me !== null"
			class="bimcde-form__self"
			variant="tertiary"
			data-cy="member-self"
			@click="chooseSelf">
			{{ t('bimcde', 'Add myself') }}
		</NcButton>
		<NcSelect
			v-model="role"
			:options="roleOptions"
			label="label"
			:inputLabel="t('bimcde', 'Role')"
			:clearable="false" />
		<NcSelect
			v-if="needsTeam && fixedTeamId === undefined"
			v-model="team"
			:options="teamOptions"
			label="label"
			:inputLabel="t('bimcde', 'Team')"
			:clearable="false" />
		<div class="bimcde-form__actions">
			<NcButton type="submit" variant="primary" :disabled="!canSubmit || saving">
				{{ submitLabel }}
			</NcButton>
		</div>
	</form>
</template>

<script setup lang="ts">
/**
 * Formulário de participação: conta ou grupo + papel (+ equipe, para os papéis de equipe).
 * O botão "Adicionar a mim mesmo" preenche a própria conta, que o autocompletar do núcleo omite.
 * Usado na aba "Membros" e no assistente de nova obra. Emite `submit` com os dados prontos para
 * a API; quem usa decide o que fazer (chamar a API ou guardar para depois).
 */
import type { MemberDraft, Principal, Team } from '../types.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import PrincipalSelect from './PrincipalSelect.vue'
import { roleLabel } from '../services/labels.ts'
import { selfPrincipal } from '../services/principals.ts'
import { ROLES, TEAM_ROLES } from '../types.ts'

const props = withDefaults(defineProps<{
	teams: Pick<Team, 'id' | 'code' | 'name'>[]
	saving?: boolean
	submitLabel?: string
	/** Equipe fixa (tela Equipes): só os papéis de equipe e sem escolha de equipe. */
	fixedTeamId?: number
}>(), {
	saving: false,
	fixedTeamId: undefined,
	submitLabel: undefined,
})
const emit = defineEmits<{ submit: [draft: MemberDraft] }>()

const principal = ref<Principal | null>(null)
const roleOptions = (props.fixedTeamId === undefined ? ROLES : TEAM_ROLES).map((r) => ({ id: r, label: roleLabel(r) }))
const role = ref(roleOptions.find((r) => r.id === 'team_member') ?? roleOptions[0])
const teamOptions = computed(() => props.teams.map((x) => ({ id: x.id, code: x.code, label: `${x.code} – ${x.name}` })))
const team = ref<{ id: number, code: string, label: string } | null>(teamOptions.value.find((x) => x.id === props.fixedTeamId) ?? null)
const needsTeam = computed(() => TEAM_ROLES.includes(role.value.id))
const canSubmit = computed(() => principal.value !== null && (!needsTeam.value || team.value !== null))
const submitLabel = computed(() => props.submitLabel ?? t('bimcde', 'Add member'))

const me = getCurrentUser()

/**
 * Escolhe a própria conta. O autocompletar do núcleo nunca a mostra, e o gestor que também
 * trabalha numa equipe precisa conseguir se incluir sem recorrer ao `occ`.
 */
function chooseSelf(): void {
	if (me !== null) {
		principal.value = selfPrincipal(me)
	}
}

/** Entrega a participação e limpa a conta escolhida (papel e equipe ficam para a próxima). */
function submit(): void {
	if (!canSubmit.value || principal.value === null) {
		return
	}
	emit('submit', {
		principal: principal.value,
		role: role.value.id,
		teamId: needsTeam.value ? (team.value?.id ?? null) : null,
		teamCode: needsTeam.value ? (team.value?.code ?? null) : null,
	})
	principal.value = null
}
</script>
