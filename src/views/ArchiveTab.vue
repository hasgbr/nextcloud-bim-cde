<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Archive and retention') }}</h3>
		<p class="bimcde-muted">
			{{ t('bimcde', 'Archiving moves the current shared and published copies of a container to the archive area, checked against their checksums, and keeps the full history. The retention period is only informative: the app warns before it ends and never deletes anything by itself.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading')" />
		<template v-else>
			<h4>{{ t('bimcde', 'Retention period') }}</h4>
			<NcNoteCard v-if="retention && retention.expired > 0" type="warning" data-cy="retention-expired">
				{{ n('bimcde', '%n archived container is past its retention period.', '%n archived containers are past their retention period.', retention.expired) }}
			</NcNoteCard>
			<NcNoteCard v-if="retention && retention.expiring > 0" type="info" data-cy="retention-expiring">
				{{ n('bimcde', '%n archived container reaches the end of its retention period within {days} days.', '%n archived containers reach the end of their retention period within {days} days.', retention.expiring, { days: retention.warnDays }) }}
			</NcNoteCard>
			<div v-if="isAdmin" class="bimcde-archive__row">
				<NcTextField
					v-model="years"
					type="number"
					:label="t('bimcde', 'Retention period (years, 0 for none)')"
					data-cy="retention-years" />
				<NcButton :disabled="busy" data-cy="retention-save" @click="saveRetention">
					{{ t('bimcde', 'Save') }}
				</NcButton>
			</div>
			<p v-else class="bimcde-muted">
				{{ retention && retention.years > 0 ? t('bimcde', 'Retention period: {years} years', { years: retention.years }) : t('bimcde', 'No retention period defined.') }}
			</p>
			<NcEmptyContent v-if="!retention || retention.items.length === 0" :name="t('bimcde', 'No archived containers yet')" />
			<table v-else class="bimcde-table" data-cy="retention-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Container') }}</th>
						<th>{{ t('bimcde', 'Team') }}</th>
						<th>{{ t('bimcde', 'Archived on') }}</th>
						<th>{{ t('bimcde', 'Retention ends') }}</th>
						<th>{{ t('bimcde', 'Status') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="i in retention.items" :key="i.id">
						<td>
							<code>{{ i.containerId }}</code>
							<br><span v-if="i.title" class="bimcde-muted">{{ i.title }}</span>
						</td>
						<td>{{ i.teamCode }}</td>
						<td>{{ dateOf(i.archivedAt) }}</td>
						<td>{{ dateOf(i.expiresAt) }}</td>
						<td>{{ retentionLabel(i.status) }}</td>
					</tr>
				</tbody>
			</table>

			<template v-if="isAdmin && project.status === 'active' && project.mode === 'iso'">
				<h4>{{ t('bimcde', 'Archive a container') }}</h4>
				<p v-if="open.length === 0" class="bimcde-muted">
					{{ t('bimcde', 'There are no containers to archive.') }}
				</p>
				<table v-else class="bimcde-table">
					<tbody>
						<tr v-for="c in open" :key="c.id" data-cy="archive-row">
							<td>
								<code>{{ c.containerId }}</code> <span v-if="c.title" class="bimcde-muted">{{ c.title }}</span>
							</td>
							<td>{{ c.label }}</td>
							<td>
								<NcButton data-cy="archive-start" @click="startArchive(c)">
									{{ t('bimcde', 'Archive') }}
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>

				<h4>{{ t('bimcde', 'Close the project') }}</h4>
				<p class="bimcde-muted">
					{{ t('bimcde', 'Closing makes every share read-only, copies the work in progress to the archive area and writes a final report. It needs no review request or delivery package in progress.') }}
				</p>
				<NcNoteCard
					v-for="b in closure?.blockers ?? []"
					:key="b"
					type="warning"
					:text="b" />
				<NcButton
					variant="error"
					:disabled="busy || !closure?.canClose"
					data-cy="close-start"
					@click="closing = true">
					{{ t('bimcde', 'Close project') }}
				</NcButton>
			</template>

			<template v-if="project.status === 'closed'">
				<h4>{{ t('bimcde', 'Project closed') }}</h4>
				<p v-if="closure?.closure" data-cy="closed-info">
					{{ t('bimcde', 'Closed on {date}.', { date: dateOf(closure.closure.closed_at) }) }}
					<template v-if="closure.closure.reason">
						{{ closure.closure.reason }}
					</template>
				</p>
				<NcNoteCard
					v-for="w in warnings"
					:key="w"
					type="warning"
					:text="w" />
				<NcButton
					v-if="isAdmin && closure && closure.closure && !(closure.closure.shares && closure.closure.wip && closure.closure.report)"
					:disabled="busy"
					data-cy="close-resume"
					@click="confirmClose('')">
					{{ t('bimcde', 'Finish closing') }}
				</NcButton>
			</template>
		</template>

		<NcDialog
			v-if="archiving"
			:name="t('bimcde', 'Archive {id}?', { id: archiving.containerId })"
			size="normal"
			@closing="archiving = null">
			<p>{{ t('bimcde', 'The container becomes archived and read-only. This cannot be undone.') }}</p>
			<NcTextField v-model="reason" :label="t('bimcde', 'Reason (optional)')" data-cy="archive-reason" />
			<template #actions>
				<NcButton @click="archiving = null">
					{{ t('bimcde', 'Close') }}
				</NcButton>
				<NcButton
					variant="error"
					:disabled="busy"
					data-cy="archive-confirm"
					@click="confirmArchive">
					{{ t('bimcde', 'Archive') }}
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog
			v-if="closing"
			:name="t('bimcde', 'Close this project?')"
			size="normal"
			@closing="closing = false">
			<p>{{ t('bimcde', 'Every share becomes read-only for everyone, including the project administrators. This cannot be undone from the app.') }}</p>
			<NcTextField v-model="reason" :label="t('bimcde', 'Reason (optional)')" data-cy="close-reason" />
			<template #actions>
				<NcButton @click="closing = false">
					{{ t('bimcde', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="error"
					:disabled="busy"
					data-cy="close-confirm"
					@click="confirmClose(reason)">
					{{ t('bimcde', 'Close project') }}
				</NcButton>
			</template>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Arquivo": prazo de retenção e situação dos contêineres arquivados (administrador e parte líder),
 * arquivamento de um contêiner e encerramento da obra (só o administrador; o servidor confere de novo).
 */
import type { Closure, Retention } from '../services/archive.ts'
import type { ContainerItem } from '../services/reviews.ts'
import type { Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { archiveApi, dateOf, retentionLabel } from '../services/archive.ts'
import { reviewsApi } from '../services/reviews.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()
const emit = defineEmits<{ (e: 'changed'): void }>()

const loading = ref(true)
const busy = ref(false)
const error = ref('')
const retention = ref<Retention | null>(null)
const closure = ref<Closure | null>(null)
const containers = ref<ContainerItem[]>([])
const years = ref('0')
const reason = ref('')
const archiving = ref<ContainerItem | null>(null)
const closing = ref(false)
const warnings = ref<string[]>([])

/** Contêineres que ainda podem ser arquivados. */
const open = computed(() => containers.value.filter((c) => c.state !== 'archived'))

/** Lê o prazo, o encerramento e os contêineres. */
async function load(): Promise<void> {
	try {
		retention.value = await archiveApi.retention(props.project.id)
		years.value = String(retention.value.years)
		if (props.isAdmin) {
			closure.value = await archiveApi.closure(props.project.id)
			containers.value = props.project.mode === 'iso' ? (await reviewsApi.containers(props.project.id)).items : []
		}
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 * Executa uma ação e relê a aba.
 *
 * @param action chamada à API
 */
async function run(action: () => Promise<unknown>): Promise<void> {
	busy.value = true
	try {
		await action()
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = false
		await load()
	}
}

/** Grava o prazo de retenção. */
async function saveRetention(): Promise<void> {
	const value = Number.parseInt(years.value, 10)
	await run(async () => {
		retention.value = await archiveApi.setRetention(props.project.id, Number.isNaN(value) ? 0 : value)
		showSuccess(t('bimcde', 'Retention period saved'))
	})
}

/**
 * Abre a confirmação de arquivamento.
 *
 * @param c contêiner
 */
function startArchive(c: ContainerItem): void {
	reason.value = ''
	archiving.value = c
}

/** Arquiva o contêiner escolhido. */
async function confirmArchive(): Promise<void> {
	if (!archiving.value) {
		return
	}
	const c = archiving.value
	const text = reason.value
	archiving.value = null
	await run(async () => {
		await archiveApi.archive(props.project.id, c.id, text)
		showSuccess(t('bimcde', 'Container archived'))
	})
}

/**
 * Encerra a obra, ou conclui o que ficou pendente.
 *
 * @param text motivo
 */
async function confirmClose(text: string): Promise<void> {
	closing.value = false
	await run(async () => {
		const out = await archiveApi.close(props.project.id, text)
		warnings.value = out.warnings ?? []
		showSuccess(t('bimcde', 'Project closed'))
		emit('changed')
	})
}

onMounted(load)
</script>

<style scoped>
.bimcde-archive__row {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	align-items: flex-end;
	max-width: 480px;
}
</style>
