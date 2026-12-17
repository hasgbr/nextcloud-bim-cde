<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Task teams') }}</h3>
		<table v-if="project.teams.length" class="bimcde-table">
			<thead>
				<tr>
					<th>{{ t('bimcde', 'Code') }}</th>
					<th>{{ t('bimcde', 'Name') }}</th>
					<th>{{ t('bimcde', 'Organization') }}</th>
					<th>{{ t('bimcde', 'Members') }}</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="team in project.teams" :key="team.id">
					<td>{{ team.code }}</td>
					<td>{{ team.name }}</td>
					<td>{{ team.organization ?? '' }}</td>
					<td>
						<ul class="bimcde-team-members">
							<li v-for="m in membersOf(team.id)" :key="m.id">
								{{ m.displayName }}
								<span class="bimcde-muted">({{ roleLabel(m.role) }})</span>
							</li>
						</ul>
						<p v-if="membersOf(team.id).length === 0" class="bimcde-muted">
							{{ t('bimcde', 'No members yet.') }}
						</p>
						<NcButton
							v-if="canAddMembers"
							variant="tertiary"
							data-cy="team-add-member"
							:aria-label="t('bimcde', 'Add members to team {code}', { code: team.code })"
							@click="adding = adding === team.id ? null : team.id">
							{{ t('bimcde', 'Add members') }}
						</NcButton>
						<MemberForm
							v-if="canAddMembers && adding === team.id"
							:teams="project.teams"
							:fixedTeamId="team.id"
							:saving="savingMember"
							@submit="addMember" />
					</td>
				</tr>
			</tbody>
		</table>
		<p v-else class="bimcde-muted">
			{{ t('bimcde', 'This project has no teams.') }}
		</p>

		<NcNoteCard v-if="memberError" type="error" :text="memberError" />

		<template v-if="isAdmin && project.mode === 'iso' && project.status === 'active'">
			<h3>{{ t('bimcde', 'New team') }}</h3>
			<p class="bimcde-muted">
				{{ t('bimcde', 'Creating a team creates its work in progress folder, its group and its share.') }}
			</p>
			<form class="bimcde-form" @submit.prevent="submit">
				<NcTextField
					v-model="code"
					:label="t('bimcde', 'Code (e.g. ELE)')"
					:error="code !== '' && !codeValid"
					:helperText="code !== '' && !codeValid ? t('bimcde', 'Capital letters, digits, - or _, up to 16 characters.') : ''"
					required />
				<NcTextField v-model="name" :label="t('bimcde', 'Name')" required />
				<NcTextField v-model="organization" :label="t('bimcde', 'Organization (optional)')" />
				<div class="bimcde-form__actions">
					<NcButton type="submit" variant="primary" :disabled="!canSubmit || saving">
						{{ t('bimcde', 'Create team') }}
					</NcButton>
				</div>
			</form>
			<NcNoteCard v-if="error" type="error" :text="error" />
		</template>
		<p v-else-if="isAdmin && project.mode === 'legacy'" class="bimcde-muted">
			{{ t('bimcde', 'The teams of a legacy project come from its folder map and cannot be added here.') }}
		</p>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Equipes": lista as equipes de tarefa; o administrador cria novas (obra ISO ativa) e,
 * também o administrador, adiciona membros direto na equipe.
 */
import type { Member, MemberDraft, Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import MemberForm from '../components/MemberForm.vue'
import { api } from '../services/api.ts'
import { roleLabel } from '../services/labels.ts'
import { TEAM_CODE } from '../services/validation.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()
const emit = defineEmits<{ changed: [] }>()

const code = ref('')
const name = ref('')
const organization = ref('')
const saving = ref(false)
const error = ref('')

const members = ref<Member[]>([])
const adding = ref<number | null>(null)
const savingMember = ref(false)
const memberError = ref('')
const canAddMembers = computed(() => props.isAdmin && props.project.status === 'active')

const codeValid = computed(() => TEAM_CODE.test(code.value))
const canSubmit = computed(() => codeValid.value && name.value.trim() !== '')

/**
 * Participações ativas de uma equipe.
 *
 * @param teamId id da equipe
 */
function membersOf(teamId: number): Member[] {
	return members.value.filter((m) => m.teamId === teamId && m.endedAt === null)
}

/** Lê as participações da obra (a lista de membros por equipe). */
async function loadMembers(): Promise<void> {
	memberError.value = ''
	try {
		members.value = await api.members(props.project.id, false)
	} catch (e: unknown) {
		memberError.value = (e as Error).message
	}
}

/**
 * Adiciona a participação na equipe escolhida.
 *
 * @param d dados do formulário
 */
async function addMember(d: MemberDraft): Promise<void> {
	savingMember.value = true
	memberError.value = ''
	try {
		await api.addMember(props.project.id, { principalType: d.principal.type, principalId: d.principal.id, role: d.role, teamId: d.teamId })
		showSuccess(t('bimcde', '{name} added.', { name: d.principal.label }))
		await loadMembers()
	} catch (e: unknown) {
		memberError.value = (e as Error).message
	} finally {
		savingMember.value = false
	}
}

watch(() => props.project.id, loadMembers, { immediate: true })

/** Cria a equipe e recarrega a obra. */
async function submit(): Promise<void> {
	saving.value = true
	error.value = ''
	try {
		const team = await api.addTeam(props.project.id, {
			code: code.value,
			name: name.value.trim(),
			organization: organization.value.trim() || undefined,
		})
		showSuccess(t('bimcde', 'Team {code} created.', { code: team.code }))
		code.value = ''
		name.value = ''
		organization.value = ''
		emit('changed')
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		saving.value = false
	}
}
</script>

<style scoped>
.bimcde-team-members {
	margin: 0 0 4px;
	padding: 0;
	list-style: none;
}
</style>
