<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="bimcde-sidebar">
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading CDE information')" />
		<NcEmptyContent
			v-else-if="error"
			:name="t('bimcde', 'Could not load the CDE information.')"
			:description="error" />
		<NcEmptyContent
			v-else-if="ctx && !ctx.inProject"
			:name="t('bimcde', 'Outside a CDE project')"
			:description="t('bimcde', 'This item is not part of a CDE project.')" />
		<dl v-else-if="ctx?.project" class="bimcde-sidebar__facts">
			<dt>{{ t('bimcde', 'Project') }}</dt>
			<dd>
				<a :href="projectUrl">{{ ctx.project.code }} – {{ ctx.project.name }}</a>
			</dd>
			<dt>{{ t('bimcde', 'Area') }}</dt>
			<dd>{{ contextAreaLabel(ctx.area) }}</dd>
			<template v-if="ctx.team">
				<dt>{{ t('bimcde', 'Team') }}</dt>
				<dd>{{ ctx.team.code }} – {{ ctx.team.name }}</dd>
			</template>
			<dt>{{ t('bimcde', 'Your role') }}</dt>
			<dd>{{ roles }}</dd>
			<dt>{{ t('bimcde', 'Your access') }}</dt>
			<dd>{{ permissionText(ctx.permissions) }}</dd>
		</dl>
		<form
			v-if="canSubmit && ctx?.project"
			class="bimcde-sidebar__submit"
			data-cy="submit-review"
			@submit.prevent="submit">
			<h4>{{ t('bimcde', 'Send for review') }}</h4>
			<NcNoteCard v-if="submitError" type="error" :text="submitError" />
			<NcNoteCard v-if="submitted" type="success" :text="t('bimcde', 'Sent for review. The team leader was notified.')" />
			<label class="bimcde-sidebar__field">
				<span>{{ t('bimcde', 'Suitability') }}</span>
				<select v-model="suitability" required data-cy="submit-suitability">
					<option value="" disabled>
						{{ t('bimcde', 'Choose…') }}
					</option>
					<option v-for="o in options" :key="o.code" :value="o.code">
						{{ o.label }}
					</option>
				</select>
			</label>
			<NcTextField v-model="title" :label="t('bimcde', 'Title (optional)')" />
			<NcButton
				type="submit"
				variant="primary"
				:disabled="submitting || suitability === ''"
				data-cy="submit-send">
				{{ t('bimcde', 'Send for review') }}
			</NcButton>
		</form>
	</div>
</template>

<script setup lang="ts">
import type { SuitabilityOption } from '../services/reviews.ts'
import type { FileContext } from '../types.ts'

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../services/api.ts'
import { contextAreaLabel, permissionText, roleLabel } from '../services/labels.ts'
import { reviewsApi } from '../services/reviews.ts'

/**
 * Aba "CDE" da barra lateral do Files: obra, área, equipe, papel e acesso do usuário ao item
 * selecionado. Só consulta o servidor quando a aba está ativa.
 */
const props = defineProps<{
	/** Nó selecionado na barra lateral (INode do pacote files). */
	node?: { fileid?: number }
	/** Verdadeiro quando esta é a aba aberta. */
	active?: boolean
}>()

const ctx = ref<FileContext | null>(null)
const loading = ref(false)
const error = ref('')
let seq = 0

const options = ref<SuitabilityOption[]>([])
const suitability = ref('')
const title = ref('')
const submitting = ref(false)
const submitted = ref(false)
const submitError = ref('')

/** Arquivo do WIP de uma equipe do usuário: pode ser enviado para revisão (o servidor confere de novo). */
const canSubmit = computed(() => {
	const c = ctx.value
	return !!c && c.inProject && c.area === 'wip' && !c.isDir && c.team !== null
		&& c.roles.some((r) => r === 'team_lead' || r === 'team_member')
})

watch(canSubmit, async (v) => {
	if (v && options.value.length === 0 && ctx.value?.project) {
		try {
			options.value = (await reviewsApi.suitability(ctx.value.project.id)).items
		} catch (e: unknown) {
			submitError.value = e instanceof Error ? e.message : String(e)
		}
	}
})

/** Envia o arquivo selecionado para revisão. */
async function submit(): Promise<void> {
	const c = ctx.value
	const fileId = props.node?.fileid
	if (!c?.project || fileId === undefined) {
		return
	}
	submitting.value = true
	submitError.value = ''
	submitted.value = false
	try {
		await reviewsApi.submit(c.project.id, { fileId, suitability_code: suitability.value, title: title.value })
		submitted.value = true
	} catch (e: unknown) {
		submitError.value = e instanceof Error ? e.message : String(e)
	} finally {
		submitting.value = false
	}
}

const roles = computed(() => (ctx.value?.roles ?? []).map(roleLabel).join(', '))
const projectUrl = computed(() => generateUrl('/apps/bimcde/') + '#/projects/' + (ctx.value?.project?.id ?? ''))

watch(() => [props.node?.fileid, props.active] as const, async ([fileId, active]) => {
	if (!active || fileId === undefined) {
		return
	}
	const mine = ++seq
	loading.value = true
	error.value = ''
	ctx.value = null
	submitted.value = false
	submitError.value = ''
	try {
		const result = await api.fileContext(fileId)
		if (mine === seq) {
			ctx.value = result
		}
	} catch (e: unknown) {
		if (mine === seq) {
			error.value = e instanceof Error ? e.message : String(e)
		}
	} finally {
		if (mine === seq) {
			loading.value = false
		}
	}
}, { immediate: true })
</script>

<style scoped>
.bimcde-sidebar {
	padding: calc(2 * var(--default-grid-baseline));
}
.bimcde-sidebar__facts {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: var(--default-grid-baseline) calc(3 * var(--default-grid-baseline));
	margin: 0;
}
.bimcde-sidebar__submit {
	display: flex;
	flex-direction: column;
	gap: calc(2 * var(--default-grid-baseline));
	margin-top: calc(3 * var(--default-grid-baseline));
}
.bimcde-sidebar__field {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
}
.bimcde-sidebar__facts dt {
	color: var(--color-text-maxcontrast);
}
.bimcde-sidebar__facts dd {
	margin: 0;
}
</style>
