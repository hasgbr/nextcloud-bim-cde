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
				</tr>
			</thead>
			<tbody>
				<tr v-for="team in project.teams" :key="team.id">
					<td>{{ team.code }}</td>
					<td>{{ team.name }}</td>
					<td>{{ team.organization ?? '' }}</td>
				</tr>
			</tbody>
		</table>
		<p v-else class="bimcde-muted">
			{{ t('bimcde', 'This project has no teams.') }}
		</p>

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
 * Aba "Equipes": lista as equipes de tarefa; o administrador cria novas (obra ISO ativa).
 */
import type { Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../services/api.ts'
import { TEAM_CODE } from '../services/validation.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()
const emit = defineEmits<{ changed: [] }>()

const code = ref('')
const name = ref('')
const organization = ref('')
const saving = ref(false)
const error = ref('')

const codeValid = computed(() => TEAM_CODE.test(code.value))
const canSubmit = computed(() => codeValid.value && name.value.trim() !== '')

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
