<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Members') }}</h3>
		<NcCheckboxRadioSwitch
			v-if="isAdmin"
			v-model="showEnded"
			type="switch"
			@update:modelValue="load">
			{{ t('bimcde', 'Show ended participations') }}
		</NcCheckboxRadioSwitch>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading members')" />
		<table v-else class="bimcde-table">
			<thead>
				<tr>
					<th>{{ t('bimcde', 'Account or group') }}</th>
					<th>{{ t('bimcde', 'Role') }}</th>
					<th>{{ t('bimcde', 'Team') }}</th>
					<th>{{ t('bimcde', 'Since') }}</th>
					<th v-if="isAdmin">
						<span class="hidden-visually">{{ t('bimcde', 'Actions') }}</span>
					</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="m in members" :key="m.id" :class="{ 'bimcde-muted': m.endedAt !== null }">
					<td>
						{{ m.displayName }}
						<span v-if="m.principalType === 'group'" class="bimcde-muted">({{ t('bimcde', 'group') }})</span>
					</td>
					<td>{{ roleLabel(m.role) }}</td>
					<td>{{ teamCode(m.teamId) }}</td>
					<td>
						{{ dateTime(m.addedAt) }}
						<template v-if="m.endedAt !== null">
							<br>{{ t('bimcde', 'Ended on {date}: {reason}', { date: dateTime(m.endedAt), reason: m.endReason ?? '' }) }}
						</template>
					</td>
					<td v-if="isAdmin">
						<NcButton
							v-if="m.principalType === 'user'"
							data-cy="member-report"
							variant="tertiary"
							:aria-label="t('bimcde', 'Download the participation report of {name}', { name: m.displayName })"
							@click="report(m)">
							{{ t('bimcde', 'Participation report') }}
						</NcButton>
						<NcButton
							v-if="m.endedAt === null && project.status === 'active'"
							variant="tertiary"
							data-cy="member-end"
							:disabled="isLastAdmin(m)"
							:title="isLastAdmin(m) ? lastAdminHint : undefined"
							:aria-label="t('bimcde', 'End the participation of {name}', { name: m.displayName })"
							@click="ending = m">
							{{ t('bimcde', 'End participation') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<p v-if="isAdmin && project.status === 'active' && members.some(isLastAdmin)" class="bimcde-muted" data-cy="last-admin-hint">
			{{ lastAdminHint }}
		</p>

		<template v-if="isAdmin && project.status === 'active'">
			<h3>{{ t('bimcde', 'Add member') }}</h3>
			<MemberForm :teams="project.teams" :saving="saving" @submit="add" />
		</template>

		<NcDialog
			v-if="ending"
			:open="true"
			:name="t('bimcde', 'End participation')"
			:buttons="dialogButtons"
			@update:open="(v) => { if (!v) ending = null }">
			<p>
				{{ t('bimcde', '{name} will lose the access given by this participation. The record is kept in the audit trail.', { name: ending.displayName }) }}
			</p>
			<NcTextArea v-model="reason" :label="t('bimcde', 'Reason (required)')" required />
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Membros": participações da obra. O administrador adiciona contas ou grupos com papel e
 * equipe e encerra participações (com motivo; o registro é mantido). A última participação de
 * administrador não pode ser encerrada (a obra ficaria sem quem a administre pela interface).
 */
import type { Member, MemberDraft, Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import MemberForm from '../components/MemberForm.vue'
import { api, downloadFile } from '../services/api.ts'
import { memberReportUrl } from '../services/audit.ts'
import { dateTime, roleLabel } from '../services/labels.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const members = ref<Member[]>([])
const loading = ref(false)
const saving = ref(false)
const error = ref('')
const showEnded = ref(false)
const ending = ref<Member | null>(null)
const reason = ref('')

const dialogButtons = computed(() => [
	{ label: t('bimcde', 'Cancel'), callback: () => { ending.value = null } },
	{
		label: t('bimcde', 'End participation'),
		variant: 'error' as const,
		disabled: reason.value.trim() === '',
		callback: () => { end() },
	},
])

const lastAdminHint = t('bimcde', 'This is the last administrator of the project. Add another administrator before ending this participation.')

/**
 * Única participação de administrador ainda ativa? O servidor faz a conferência definitiva (também
 * descarta contas desativadas); aqui só evita oferecer um botão que daria erro.
 *
 * @param m participação
 */
function isLastAdmin(m: Member): boolean {
	return m.role === 'admin' && m.endedAt === null
		&& !members.value.some((x) => x.id !== m.id && x.role === 'admin' && x.endedAt === null)
}

/**
 * Código da equipe de uma participação.
 *
 * @param teamId id da equipe
 */
function teamCode(teamId: number | null): string {
	return teamId === null ? '' : (props.project.teams.find((x) => x.id === teamId)?.code ?? '')
}

/** Lê as participações (com as encerradas, se pedido). */
async function load(): Promise<void> {
	loading.value = true
	error.value = ''
	try {
		members.value = await api.members(props.project.id, showEnded.value)
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 * Baixa o relatório de participação (CSV) de um membro.
 *
 * @param m participação
 */
async function report(m: Member): Promise<void> {
	error.value = ''
	try {
		await downloadFile(memberReportUrl(props.project.id, m.id, 'csv'), `${props.project.code}-participation-${m.principalId}.csv`)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 * Adiciona a participação.
 *
 * @param d dados do formulário
 */
async function add(d: MemberDraft): Promise<void> {
	saving.value = true
	error.value = ''
	try {
		await api.addMember(props.project.id, { principalType: d.principal.type, principalId: d.principal.id, role: d.role, teamId: d.teamId })
		showSuccess(t('bimcde', '{name} added.', { name: d.principal.label }))
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		saving.value = false
	}
}

/** Encerra a participação escolhida, com o motivo informado. */
async function end(): Promise<void> {
	const m = ending.value
	if (!m || reason.value.trim() === '') {
		return
	}
	error.value = ''
	try {
		await api.endMember(props.project.id, m.id, reason.value.trim())
		showSuccess(t('bimcde', 'Participation of {name} ended.', { name: m.displayName }))
		ending.value = null
		reason.value = ''
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
		ending.value = null
	}
}

watch(() => props.project.id, load, { immediate: true })
</script>
