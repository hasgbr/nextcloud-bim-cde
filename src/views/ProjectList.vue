<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<main class="bimcde-page">
		<h2>{{ t('bimcde', 'Common Data Environment') }}</h2>
		<NcNoteCard v-if="config.setupPending" type="warning" data-cy="setup-pending">
			{{ t('bimcde', 'The CDE BIM setup is not finished: the service account or the trash bin and versions retention still need attention.') }}
			<a :href="config.setupUrl">{{ t('bimcde', 'Open Administration › CDE BIM') }}</a>
		</NcNoteCard>
		<NcNoteCard v-if="store.error" type="error" :text="store.error" />
		<NcLoadingIcon v-else-if="store.loading && !store.loaded" :name="t('bimcde', 'Loading projects')" />
		<NcEmptyContent
			v-else-if="store.projects.length === 0"
			:name="t('bimcde', 'No projects yet')"
			:description="config.canCreate
				? t('bimcde', 'Create the first project with the button on the left.')
				: t('bimcde', 'You do not take part in any project. Ask a CDE administrator to add you.')">
			<template #icon>
				<NcIconSvgWrapper :path="mdiOfficeBuilding" />
			</template>
		</NcEmptyContent>
		<ul v-else class="bimcde-cards">
			<li v-for="p in store.projects" :key="p.id">
				<RouterLink class="bimcde-card" :to="{ path: `/projects/${p.id}` }">
					<span class="bimcde-card__code">{{ p.code }}</span>
					<span class="bimcde-card__name">{{ p.name }}</span>
					<span class="bimcde-card__roles">{{ p.roles.map(roleLabel).join(', ') }}</span>
					<span class="bimcde-card__meta">
						{{ n('bimcde', '%n team', '%n teams', p.teams.length) }}
						<template v-if="p.mode === 'legacy'"> · {{ t('bimcde', 'Legacy structure') }}</template>
						<template v-if="p.status === 'closed'"> · {{ t('bimcde', 'Closed') }}</template>
					</span>
				</RouterLink>
			</li>
		</ul>
	</main>
</template>

<script setup lang="ts">
/**
 * Página inicial: cartões com as obras de que o usuário participa e o papel dele em cada uma.
 */
import { mdiOfficeBuilding } from '@mdi/js'
import { n, t } from '@nextcloud/l10n'
import { RouterLink } from 'vue-router'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { roleLabel } from '../services/labels.ts'
import { pageConfig, store } from '../services/store.ts'

const config = pageConfig()
</script>

<style scoped lang="scss">
.bimcde-cards {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(260px, 1fr));
	gap: calc(var(--default-grid-baseline) * 3);
	margin-block-start: calc(var(--default-grid-baseline) * 3);
}

.bimcde-card {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	padding: calc(var(--default-grid-baseline) * 3);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	color: var(--color-main-text);

	&:hover,
	&:focus-visible {
		background-color: var(--color-background-hover);
	}

	&__code {
		font-weight: bold;
		font-size: 1.2em;
	}

	&__roles,
	&__meta {
		color: var(--color-text-maxcontrast);
	}
}
</style>
