<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<main class="bimcde-page">
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-else-if="!project" :name="t('bimcde', 'Loading project')" />
		<template v-else>
			<header class="bimcde-project__header">
				<h2>{{ project.code }} – {{ project.name }}</h2>
				<p v-if="project.description" class="bimcde-muted">
					{{ project.description }}
				</p>
				<p class="bimcde-project__actions">
					<NcButton
						:href="viewerHref"
						target="_blank"
						rel="noopener"
						data-cy="open-federated">
						{{ t('bimcde', 'Open federated model') }}
					</NcButton>
				</p>
				<p class="bimcde-muted">
					{{ t('bimcde', 'Your role: {roles}', { roles: project.roles.map(roleLabel).join(', ') }) }}
					<template v-if="project.mode === 'legacy'">
						· {{ t('bimcde', 'Legacy structure') }}
					</template>
					<template v-if="project.status === 'closed'">
						· {{ t('bimcde', 'Closed') }}
					</template>
				</p>
			</header>
			<nav class="bimcde-tabs" :aria-label="t('bimcde', 'Project sections')">
				<RouterLink v-for="tab in tabs" :key="tab.name" :to="{ name: tab.name, params: { id } }">
					{{ tab.label }}
				</RouterLink>
			</nav>
			<RouterView :project="project" :isAdmin="isAdmin" @changed="reload" />
		</template>
	</main>
</template>

<script setup lang="ts">
/**
 * Página de uma obra: cabeçalho e abas (equipes, participações, permissões, lixeira, auditoria).
 * A lixeira aparece para o administrador e para líderes de equipe (obras ISO).
 * A aba de auditoria só aparece para o administrador da obra (o servidor também barra).
 */
import type { Project } from '../types.ts'

import { t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, ref, watch } from 'vue'
import { RouterLink, RouterView } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { viewerPath } from '../files/viewerEntry.ts'
import { api } from '../services/api.ts'
import { roleLabel } from '../services/labels.ts'
import { upsertProject } from '../services/store.ts'

const props = defineProps<{ id: number }>()

const project = ref<Project | null>(null)
const error = ref('')

/** Visualizador aberto na lista de modelos da obra (o usuário escolhe quais federar). */
const viewerHref = computed(() => generateUrl(viewerPath([], project.value?.code ?? '')))

const isAdmin = computed(() => project.value?.roles.includes('admin') ?? false)
const canRestore = computed(() => isAdmin.value || (project.value?.roles.includes('team_lead') ?? false))

/** Leitores não veem apontamentos (o servidor também recusa). */
const canSeeIssues = computed(() => project.value?.roles.some((r) => r !== 'reader') ?? false)

const tabs = computed(() => [
	...(canSeeIssues.value ? [{ name: 'issues', label: t('bimcde', 'Issues') }] : []),
	{ name: 'members', label: t('bimcde', 'Members') },
	{ name: 'teams', label: t('bimcde', 'Teams') },
	{ name: 'permissions', label: t('bimcde', 'Permissions') },
	...(project.value?.mode === 'iso' && project.value.roles.some((r) => r !== 'reader') ? [{ name: 'reviews', label: t('bimcde', 'Reviews') }] : []),
	...(project.value?.mode === 'iso' && project.value.roles.some((r) => r !== 'reader') ? [{ name: 'packages', label: t('bimcde', 'Packages') }] : []),
	...(project.value?.mode === 'iso' && project.value.roles.some((r) => r !== 'reader') ? [{ name: 'deliverables', label: t('bimcde', 'Deliveries') }] : []),
	...(project.value?.mode === 'iso' && project.value.roles.some((r) => r !== 'reader') ? [{ name: 'metadata', label: t('bimcde', 'Metadata') }] : []),
	{ name: 'naming', label: t('bimcde', 'File names') },
	...(canRestore.value && project.value?.mode === 'iso' ? [{ name: 'trash', label: t('bimcde', 'Project trash') }] : []),
	...(canRestore.value && project.value?.mode === 'iso' ? [{ name: 'archive', label: t('bimcde', 'Archive') }] : []),
	...(isAdmin.value ? [{ name: 'audit', label: t('bimcde', 'Audit trail') }] : []),
])

/** Relê a obra (depois de criar equipe, por exemplo). */
async function reload(): Promise<void> {
	error.value = ''
	try {
		project.value = await api.project(props.id)
		upsertProject(project.value)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

watch(() => props.id, () => {
	project.value = null
	reload()
}, { immediate: true })
</script>

<style scoped lang="scss">
.bimcde-project__actions {
	margin-block: calc(var(--default-grid-baseline) * 2);
}

.bimcde-tabs {
	display: flex;
	flex-wrap: nowrap;
	gap: var(--default-grid-baseline);
	overflow-x: auto;
	scrollbar-width: thin;
	border-block-end: 1px solid var(--color-border);
	margin-block: calc(var(--default-grid-baseline) * 3);

	a {
		flex: 0 0 auto;
		white-space: nowrap;
		border-radius: var(--border-radius-element) var(--border-radius-element) 0 0;
		padding: calc(var(--default-grid-baseline) * 2) calc(var(--default-grid-baseline) * 3);
		border-block-end: 3px solid transparent;
		color: var(--color-main-text);

		&:hover {
			background-color: var(--color-background-hover);
		}

		&.router-link-active {
			border-block-end-color: var(--color-primary-element);
			font-weight: bold;
		}
	}
}
</style>
