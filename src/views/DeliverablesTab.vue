<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Delivery plan') }}</h3>
		<p class="bimcde-muted">
			{{ plan?.canSeeAll ? t('bimcde', 'The master plan (MIDP) lists what every team has to deliver. An item becomes delivered by itself when the container with that ID reaches the target state.') : t('bimcde', 'Your team plan (TIDP) lists what your team has to deliver. An item becomes delivered by itself when the container with that ID reaches the target state.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading')" />
		<template v-else-if="plan">
			<div class="bimcde-dl__cards" data-cy="dl-indicators">
				<div><strong>{{ plan.indicators.total.total }}</strong><span>{{ t('bimcde', 'Planned') }}</span></div>
				<div><strong>{{ plan.indicators.total.delivered }}</strong><span>{{ t('bimcde', 'Delivered') }}</span></div>
				<div><strong>{{ plan.indicators.total.late }}</strong><span>{{ t('bimcde', 'Delivered late') }}</span></div>
				<div><strong>{{ plan.indicators.total.overdue }}</strong><span>{{ t('bimcde', 'Overdue') }}</span></div>
				<div><strong>{{ plan.indicators.total.pending }}</strong><span>{{ t('bimcde', 'Pending') }}</span></div>
			</div>

			<table v-if="plan.indicators.byMilestone.length > 0" class="bimcde-table" data-cy="dl-milestones">
				<caption>{{ t('bimcde', 'Planned versus delivered, by milestone') }}</caption>
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Milestone') }}</th>
						<th>{{ t('bimcde', 'Planned') }}</th>
						<th>{{ t('bimcde', 'Delivered') }}</th>
						<th>{{ t('bimcde', 'Overdue') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="m in plan.indicators.byMilestone" :key="m.milestone ?? ''">
						<td>{{ m.milestone ?? t('bimcde', 'No milestone') }}</td>
						<td>{{ m.total }}</td>
						<td>{{ m.delivered }}</td>
						<td>{{ m.overdue }}</td>
					</tr>
				</tbody>
			</table>

			<div class="bimcde-dl__bar">
				<label v-if="plan.teams.length > 1">
					{{ t('bimcde', 'Team') }}
					<select v-model="teamFilter" data-cy="dl-team-filter">
						<option value="">{{ t('bimcde', 'All teams') }}</option>
						<option v-for="tm in plan.teams" :key="tm.id" :value="tm.code">{{ tm.code }}</option>
					</select>
				</label>
				<NcButton
					v-if="plan.canEdit"
					variant="primary"
					data-cy="dl-add"
					@click="openForm(null)">
					{{ t('bimcde', 'Add deliverable') }}
				</NcButton>
				<NcButton data-cy="dl-export-csv" @click="download('csv')">
					{{ t('bimcde', 'Export CSV') }}
				</NcButton>
				<NcButton data-cy="dl-export-xlsx" @click="download('xlsx')">
					{{ t('bimcde', 'Export XLSX') }}
				</NcButton>
			</div>

			<NcEmptyContent v-if="shown.length === 0" :name="t('bimcde', 'No deliverables planned yet')" />
			<table v-else class="bimcde-table" data-cy="dl-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Container ID') }}</th>
						<th>{{ t('bimcde', 'Team') }}</th>
						<th>{{ t('bimcde', 'Milestone') }}</th>
						<th>{{ t('bimcde', 'Due date') }}</th>
						<th>{{ t('bimcde', 'Target state') }}</th>
						<th>{{ t('bimcde', 'Status') }}</th>
						<th />
					</tr>
				</thead>
				<tbody>
					<tr
						v-for="d in shown"
						:key="d.id"
						data-cy="dl-row"
						:data-status="d.status">
						<td>
							<code>{{ d.containerId }}</code>
							<br><span class="bimcde-muted">{{ d.title }}</span>
						</td>
						<td>{{ d.teamCode }}</td>
						<td>{{ d.milestone ?? '—' }}</td>
						<td>{{ d.dueDate ?? '—' }}</td>
						<td>{{ targetLabel(d.targetState) }}</td>
						<td>
							{{ statusLabel(d.status) }}
							<template v-if="d.deliveredAt">
								<br><span class="bimcde-muted">{{ d.deliveredAt }}<template v-if="d.late"> · {{ t('bimcde', 'late') }}</template></span>
							</template>
						</td>
						<td>
							<template v-if="canEditTeam(d.teamId)">
								<NcButton data-cy="dl-edit" @click="openForm(d)">
									{{ t('bimcde', 'Edit') }}
								</NcButton>
								<NcButton variant="error" data-cy="dl-delete" @click="remove(d)">
									{{ t('bimcde', 'Remove') }}
								</NcButton>
							</template>
						</td>
					</tr>
				</tbody>
			</table>

			<template v-if="plan.canEdit">
				<h4>{{ t('bimcde', 'Import from a spreadsheet') }}</h4>
				<p class="bimcde-muted">
					{{ t('bimcde', 'Send a CSV or XLSX file exported from this plan. Existing items are matched by container ID and target state. Nothing is saved until you confirm, and a single error stops the whole import.') }}
				</p>
				<input
					ref="fileInput"
					class="bimcde-file"
					type="file"
					accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
					:aria-label="t('bimcde', 'Spreadsheet file (CSV or XLSX)')"
					data-cy="dl-file"
					@change="onFile">
				<NcNoteCard v-if="report" :type="report.errors > 0 ? 'error' : report.applied ? 'success' : 'info'" data-cy="dl-report">
					<template v-if="report.applied">
						{{ t('bimcde', 'Import done: {created} created, {updated} updated, {unchanged} unchanged.', { created: report.created, updated: report.updated, unchanged: report.unchanged }) }}
					</template>
					<template v-else>
						{{ t('bimcde', 'Simulation: {created} to create, {updated} to update, {unchanged} unchanged, {errors} with errors.', { created: report.created, updated: report.updated, unchanged: report.unchanged, errors: report.errors }) }}
					</template>
				</NcNoteCard>
				<table v-if="report && !report.applied" class="bimcde-table" data-cy="dl-report-rows">
					<tbody>
						<tr v-for="r in report.rows" :key="r.line" :data-action="r.action">
							<td>{{ t('bimcde', 'Line {line}', { line: r.line }) }}</td>
							<td><code>{{ r.containerId }}</code></td>
							<td>{{ actionLabel(r.action) }}</td>
							<td>{{ r.messages.join(' ') }}</td>
						</tr>
					</tbody>
				</table>
				<NcButton
					v-if="report && !report.applied && report.errors === 0"
					variant="primary"
					:disabled="busy"
					data-cy="dl-apply"
					@click="applyImport">
					{{ t('bimcde', 'Apply import') }}
				</NcButton>
			</template>
		</template>

		<NcDialog
			v-if="form"
			:name="editing ? t('bimcde', 'Edit deliverable') : t('bimcde', 'Add deliverable')"
			size="normal"
			@closing="form = null">
			<NcTextField v-model="form.containerId" :label="t('bimcde', 'Container ID')" data-cy="dl-form-id" />
			<NcTextField v-model="form.title" :label="t('bimcde', 'Title')" data-cy="dl-form-title" />
			<label class="bimcde-dl__field">
				{{ t('bimcde', 'Team') }}
				<select v-model.number="form.teamId" data-cy="dl-form-team">
					<option v-for="tm in editableTeams" :key="tm.id" :value="tm.id">{{ tm.code }} – {{ tm.name }}</option>
				</select>
			</label>
			<label class="bimcde-dl__field">
				{{ t('bimcde', 'Target state') }}
				<select v-model="form.targetState" data-cy="dl-form-state">
					<option value="shared">{{ targetLabel('shared') }}</option>
					<option value="published">{{ targetLabel('published') }}</option>
				</select>
			</label>
			<NcTextField v-model="form.milestone" :label="t('bimcde', 'Milestone')" data-cy="dl-form-milestone" />
			<label class="bimcde-dl__field">
				{{ t('bimcde', 'Due date') }}
				<input v-model="form.dueDate" type="date" data-cy="dl-form-due">
			</label>
			<NcTextField v-model="form.responsible" :label="t('bimcde', 'Responsible')" data-cy="dl-form-responsible" />
			<NcNoteCard v-if="formError" type="error" :text="formError" />
			<template #actions>
				<NcButton @click="form = null">
					{{ t('bimcde', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="busy"
					data-cy="dl-form-save"
					@click="save">
					{{ t('bimcde', 'Save') }}
				</NcButton>
			</template>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Entregas": plano de entregas da obra (TIDP da equipe, MIDP do conjunto), indicadores de previsto
 * versus entregue por marco, cadastro e troca por planilha CSV/XLSX com simulação antes de aplicar.
 * Quem vê e quem edita o quê é decidido pelo servidor; a tela só esconde o que não vale.
 */
import type { Deliverable, DeliverableInput, ImportReport, Plan } from '../services/deliverables.ts'
import type { Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { downloadFile } from '../services/api.ts'
import { actionLabel, deliverablesApi, exportUrl, statusLabel, targetLabel, toBase64 } from '../services/deliverables.ts'

const props = defineProps<{ project: Project }>()

const loading = ref(true)
const busy = ref(false)
const error = ref('')
const formError = ref('')
const plan = ref<Plan | null>(null)
const teamFilter = ref('')
const form = ref<DeliverableInput | null>(null)
const editing = ref<number | null>(null)
const report = ref<ImportReport | null>(null)
const pending = ref<{ format: 'csv' | 'xlsx', content: string } | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)

const shown = computed(() => (plan.value?.items ?? []).filter((d) => teamFilter.value === '' || d.teamCode === teamFilter.value))
const editableTeams = computed(() => (plan.value?.teams ?? []).filter((tm) => tm.canEdit))

/**
 * O usuário edita itens desta equipe?
 *
 * @param teamId equipe
 */
function canEditTeam(teamId: number): boolean {
	return plan.value?.teams.some((tm) => tm.id === teamId && tm.canEdit) ?? false
}

/**
 * Baixa o plano (ou só a equipe filtrada) pela sessão, com o token CSRF.
 *
 * @param format formato do arquivo
 */
async function download(format: 'csv' | 'xlsx'): Promise<void> {
	try {
		await downloadFile(exportUrl(props.project.id, format, teamFilter.value), `deliveries.${format}`)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/** Lê o plano. */
async function load(): Promise<void> {
	try {
		plan.value = await deliverablesApi.plan(props.project.id)
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 * Abre o formulário, vazio ou com o item.
 *
 * @param d item a editar; nulo para um novo
 */
function openForm(d: Deliverable | null): void {
	formError.value = ''
	editing.value = d?.id ?? null
	form.value = d
		? { containerId: d.containerId, title: d.title, teamId: d.teamId, milestone: d.milestone ?? '', dueDate: d.dueDate ?? '', responsible: d.responsible ?? '', targetState: d.targetState }
		: { containerId: '', title: '', teamId: editableTeams.value[0]?.id ?? 0, milestone: '', dueDate: '', responsible: '', targetState: 'shared' }
}

/** Grava o item do formulário. */
async function save(): Promise<void> {
	if (!form.value) {
		return
	}
	busy.value = true
	try {
		if (editing.value === null) {
			await deliverablesApi.create(props.project.id, form.value)
		} else {
			await deliverablesApi.update(props.project.id, editing.value, form.value)
		}
		form.value = null
		showSuccess(t('bimcde', 'Deliverable saved'))
		await load()
	} catch (e: unknown) {
		formError.value = (e as Error).message
	} finally {
		busy.value = false
	}
}

/**
 * Remove um item.
 *
 * @param d item
 */
async function remove(d: Deliverable): Promise<void> {
	busy.value = true
	try {
		await deliverablesApi.remove(props.project.id, d.id)
		showSuccess(t('bimcde', 'Deliverable removed'))
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = false
	}
}

/**
 * Lê o arquivo escolhido e simula a importação.
 *
 * @param ev evento do campo de arquivo
 */
async function onFile(ev: Event): Promise<void> {
	const file = (ev.target as HTMLInputElement).files?.[0]
	report.value = null
	pending.value = null
	if (!file) {
		return
	}
	busy.value = true
	try {
		const xlsx = file.name.toLowerCase().endsWith('.xlsx')
		pending.value = xlsx
			? { format: 'xlsx', content: toBase64(await file.arrayBuffer()) }
			: { format: 'csv', content: await file.text() }
		report.value = await deliverablesApi.import(props.project.id, pending.value.format, pending.value.content, true)
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = false
	}
}

/** Aplica a importação simulada. */
async function applyImport(): Promise<void> {
	if (!pending.value) {
		return
	}
	busy.value = true
	try {
		report.value = await deliverablesApi.import(props.project.id, pending.value.format, pending.value.content, false)
		pending.value = null
		if (fileInput.value) {
			fileInput.value.value = ''
		}
		error.value = ''
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = false
	}
}

onMounted(load)
</script>

<style scoped>
.bimcde-dl__cards {
	display: flex;
	flex-wrap: wrap;
	gap: calc(3 * var(--default-grid-baseline));
	margin-block: calc(3 * var(--default-grid-baseline));
}

.bimcde-dl__cards div {
	display: flex;
	flex-direction: column;
	min-width: 110px;
	padding: calc(2 * var(--default-grid-baseline)) calc(3 * var(--default-grid-baseline));
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
}

.bimcde-dl__cards strong {
	font-size: 1.6em;
}

.bimcde-dl__bar {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	align-items: flex-end;
	margin-block: calc(3 * var(--default-grid-baseline));
}

.bimcde-dl__field {
	display: flex;
	flex-direction: column;
	margin-block: calc(2 * var(--default-grid-baseline));
}
</style>
