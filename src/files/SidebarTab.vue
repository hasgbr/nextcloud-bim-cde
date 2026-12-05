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
	</div>
</template>

<script setup lang="ts">
import type { FileContext } from '../types.ts'

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, ref, watch } from 'vue'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { api } from '../services/api.ts'
import { contextAreaLabel, permissionText, roleLabel } from '../services/labels.ts'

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
.bimcde-sidebar__facts dt {
	color: var(--color-text-maxcontrast);
}
.bimcde-sidebar__facts dd {
	margin: 0;
}
</style>
