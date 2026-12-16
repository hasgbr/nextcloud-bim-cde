<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcSettingsSection
		:name="t('bimcde', 'CDE BIM: initial setup')"
		:description="t('bimcde', 'What the app needs before the first project. Each item can be done here; the same steps exist as occ commands (occ bimcde:setup).')"
		data-cy="admin-setup">
		<NcNoteCard
			v-if="error"
			type="error"
			:text="error"
			data-cy="setup-error" />
		<NcLoadingIcon v-if="!status" :name="t('bimcde', 'Loading')" />
		<template v-else>
			<NcNoteCard v-if="status.ready" type="success" data-cy="setup-ready">
				{{ t('bimcde', 'The service account and the retention are set up. You can create projects.') }}
			</NcNoteCard>

			<h3>{{ t('bimcde', 'Service account') }}</h3>
			<NcNoteCard :type="noteType(status.serviceAccount.state)" data-cy="setup-account">
				{{ accountText }}
			</NcNoteCard>
			<NcNoteCard
				v-if="status.serviceAccount.fallbackFrom"
				type="info"
				data-cy="setup-fallback">
				{{ t('bimcde', 'The account "{taken}" already existed and was not created by the app, so it was left untouched. The app uses "{uid}" instead.', { taken: status.serviceAccount.fallbackFrom, uid: status.serviceAccount.uid }) }}
				<template v-if="status.serviceAccount.canUseExisting">
					<br>
					<NcCheckboxRadioSwitch v-model="existingConfirmed" data-cy="setup-existing-confirm">
						{{ t('bimcde', '"{taken}" is the service account. Remove its password and block its login.', { taken: status.serviceAccount.fallbackFrom }) }}
					</NcCheckboxRadioSwitch>
					<NcButton
						:disabled="busy || !existingConfirmed"
						data-cy="setup-use-existing"
						@click="useExisting">
						{{ t('bimcde', 'Use "{taken}" instead', { taken: status.serviceAccount.fallbackFrom }) }}
					</NcButton>
				</template>
			</NcNoteCard>
			<p v-if="status.serviceAccount.canCreate">
				<NcButton
					variant="primary"
					:disabled="busy"
					data-cy="setup-create-account"
					@click="createAccount">
					{{ t('bimcde', 'Create and protect the service account') }}
				</NcButton>
			</p>
			<template v-else-if="status.serviceAccount.canAdopt">
				<NcCheckboxRadioSwitch v-model="adoptConfirmed" data-cy="setup-adopt-confirm">
					{{ t('bimcde', 'This account is the service account. Remove its password and block its login.') }}
				</NcCheckboxRadioSwitch>
				<p>
					<NcButton
						variant="primary"
						:disabled="busy || !adoptConfirmed"
						data-cy="setup-adopt"
						@click="adopt">
						{{ t('bimcde', 'Protect the account') }}
					</NcButton>
				</p>
			</template>
			<p v-if="status.serviceAccount.canUseAlternative">
				{{ t('bimcde', 'If "{uid}" belongs to a person, leave it alone: the app can create and use another account.', { uid: status.serviceAccount.uid }) }}
				<NcButton
					:disabled="busy"
					data-cy="setup-alternative"
					@click="useAlternative">
					{{ t('bimcde', 'Create another service account') }}
				</NcButton>
			</p>

			<h3>{{ t('bimcde', 'Who can create projects') }}</h3>
			<p class="bimcde-muted">
				{{ t('bimcde', 'Nextcloud administrators always can. Choose groups to allow more people.') }}
			</p>
			<NcSelect
				v-model="creatorGroups"
				multiple
				:options="groupOptions"
				:loading="searching"
				:inputLabel="t('bimcde', 'Groups that can create projects')"
				label="name"
				trackBy="id"
				:filterable="false"
				data-cy="setup-creators"
				@search="searchGroups" />
			<p>
				<NcButton :disabled="busy" data-cy="setup-save-creators" @click="saveCreators">
					{{ t('bimcde', 'Save') }}
				</NcButton>
			</p>

			<h3>{{ t('bimcde', 'Trash bin and versions retention') }}</h3>
			<NcNoteCard :type="noteType(status.retention.state)" data-cy="setup-retention">
				{{ retentionText }}
			</NcNoteCard>
			<p v-if="status.retention.state === 'todo'">
				<NcButton
					variant="primary"
					:disabled="busy || !status.retention.writable"
					data-cy="setup-apply-retention"
					@click="applyRetention">
					{{ t('bimcde', 'Set the recommended retention ({value})', { value: status.retention.recommended }) }}
				</NcButton>
				<span v-if="!status.retention.writable" class="bimcde-muted">
					{{ t('bimcde', 'The Nextcloud configuration is read-only: set these values in config.php.') }}
				</span>
			</p>
		</template>
	</NcSettingsSection>
</template>

<script setup lang="ts">
/**
 * Configuração inicial assistida: conta de serviço, quem cria obras e retenção. Cada ação chama a API
 * (só administradores) e atualiza o estado devolvido.
 */
import type { GroupOption, SetupState, SetupStatus } from '../services/setup.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { loadState } from '@nextcloud/initial-state'
import { t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcSettingsSection from '@nextcloud/vue/components/NcSettingsSection'
import { setupApi } from '../services/setup.ts'

const status = ref<SetupStatus | null>(loadState<SetupStatus | null>('bimcde', 'setup', null))
const error = ref('')
const busy = ref(false)
const adoptConfirmed = ref(false)
const existingConfirmed = ref(false)
const creatorGroups = ref<GroupOption[]>(status.value?.creators.groups ?? [])
const groupOptions = ref<GroupOption[]>([])
const searching = ref(false)
let timer: ReturnType<typeof setTimeout> | undefined

const accountText = computed(() => {
	const a = status.value?.serviceAccount
	if (a === undefined) {
		return ''
	}
	switch (a.detail) {
		case 'ok': return t('bimcde', 'The account "{uid}" exists and is protected: no password, login blocked.', { uid: a.uid })
		case 'missing': return t('bimcde', 'The account "{uid}" that stores the project files does not exist yet.', { uid: a.uid })
		case 'unprotected_created': return t('bimcde', 'The account "{uid}" was created by the app, but it could not be protected. Try again.', { uid: a.uid })
		case 'not_local': return t('bimcde', 'The account "{uid}" is not a local account. The service account must be local.', { uid: a.uid })
		case 'password_changed': return t('bimcde', 'The password of "{uid}" was changed after it was protected, so someone may know it. Protect it again.', { uid: a.uid })
		case 'login_after': return t('bimcde', 'The account "{uid}" signed in after it was protected. Investigate, then protect it again.', { uid: a.uid })
		default: return t('bimcde', 'The account "{uid}" exists but its login is not blocked. If it is the service account, protect it (this removes its password).', { uid: a.uid })
	}
})

const retentionText = computed(() => {
	const r = status.value?.retention
	if (r === undefined) {
		return ''
	}
	const values = Object.entries(r.values).map(([k, v]) => `${k}: ${v}`).join('; ')
	return r.state === 'ok'
		? t('bimcde', 'The retention is safe ({values}).', { values })
		: t('bimcde', 'The current retention ({values}) lets Nextcloud delete trashed files and old versions of any age when the disk is short on space.', { values })
})

/**
 * Tipo do aviso para o estado.
 *
 * @param state estado do item
 */
function noteType(state: SetupState): 'success' | 'warning' | 'error' | 'info' {
	return state === 'ok' ? 'success' : state === 'todo' ? 'warning' : state === 'attention' ? 'error' : 'info'
}

/**
 * Executa uma ação, mostra o erro do servidor e guarda o novo estado.
 *
 * @param fn chamada à API
 * @param done mensagem de sucesso
 */
async function act(fn: () => Promise<SetupStatus>, done: string): Promise<void> {
	busy.value = true
	error.value = ''
	try {
		status.value = await fn()
		creatorGroups.value = status.value.creators.groups
		adoptConfirmed.value = false
		existingConfirmed.value = false
		showSuccess(done)
	} catch (e) {
		error.value = e instanceof Error ? e.message : String(e)
	} finally {
		busy.value = false
	}
}

const createAccount = () => act(() => setupApi.serviceAccount(false), t('bimcde', 'Service account created and protected.'))
const adopt = () => act(() => setupApi.serviceAccount(true), t('bimcde', 'Service account protected.'))
const useAlternative = () => act(() => setupApi.alternativeAccount(), t('bimcde', 'Another service account was created and protected.'))
const useExisting = () => act(() => setupApi.existingAccount(), t('bimcde', 'Service account protected.'))
const saveCreators = () => act(() => setupApi.creators(creatorGroups.value.map((g) => g.id)), t('bimcde', 'Saved.'))
const applyRetention = () => act(() => setupApi.retention(), t('bimcde', 'Retention updated.'))

/**
 * Busca grupos (com espera de 250 ms entre as teclas).
 *
 * @param query texto digitado
 */
function searchGroups(query: string): void {
	clearTimeout(timer)
	timer = setTimeout(async () => {
		searching.value = true
		try {
			groupOptions.value = (await setupApi.groups(query)).filter((g) => !g.id.startsWith('bimcde-'))
		} catch (e) {
			error.value = e instanceof Error ? e.message : String(e)
		} finally {
			searching.value = false
		}
	}, 250)
}
</script>

<style scoped>
.bimcde-muted {
	color: var(--color-text-maxcontrast);
}
</style>
