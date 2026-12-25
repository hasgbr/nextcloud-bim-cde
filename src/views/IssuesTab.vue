<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="bimcde-issues">
		<div class="bimcde-issues__header">
			<h3>{{ t('bimcde', 'Issues') }}</h3>
			<div class="bimcde-issues__view" role="group" :aria-label="t('bimcde', 'View')">
				<NcButton
					:variant="view === 'list' ? 'primary' : 'secondary'"
					:aria-pressed="view === 'list'"
					data-cy="view-list"
					@click="setView('list')">
					{{ t('bimcde', 'List') }}
				</NcButton>
				<NcButton
					:variant="view === 'board' ? 'primary' : 'secondary'"
					:aria-pressed="view === 'board'"
					data-cy="view-board"
					@click="setView('board')">
					{{ t('bimcde', 'Board') }}
				</NcButton>
			</div>
			<div class="bimcde-issues__export" role="group" :aria-label="t('bimcde', 'Export')">
				<NcButton
					variant="tertiary"
					:disabled="exporting"
					data-cy="export-bcf-30"
					:title="t('bimcde', 'Exports the issues in the filter (all, if none) as a .bcfzip file.')"
					@click="exportBcf('3.0')">
					{{ t('bimcde', 'Export BCF 3.0') }}
				</NcButton>
				<NcButton
					variant="tertiary"
					:disabled="exporting"
					data-cy="export-bcf-21"
					:title="t('bimcde', 'Exports the issues in the filter (all, if none) as a .bcfzip file.')"
					@click="exportBcf('2.1')">
					{{ t('bimcde', 'Export BCF 2.1') }}
				</NcButton>
			</div>
			<NcButton
				v-if="canCreate"
				variant="tertiary"
				data-cy="import-bcf"
				:title="t('bimcde', 'Imports issues from a .bcfzip file (BCF 2.0, 2.1 or 3.0).')"
				@click="openImport">
				{{ t('bimcde', 'Import BCF') }}
			</NcButton>
			<NcButton
				v-if="canCreate"
				variant="primary"
				data-cy="new-issue"
				@click="openNew">
				{{ t('bimcde', 'New issue') }}
			</NcButton>
		</div>

		<div class="bimcde-issues__filters">
			<NcTextField v-model="search" :label="t('bimcde', 'Search by title or number')" />
			<NcSelect
				v-model="statusFilter"
				:options="statusOptions"
				label="label"
				:inputLabel="t('bimcde', 'Status')"
				@update:modelValue="load" />
			<NcSelect
				v-model="assigneeFilter"
				:options="assigneeOptions"
				label="label"
				:inputLabel="t('bimcde', 'Assignee')"
				@update:modelValue="load" />
			<NcCheckboxRadioSwitch v-model="onlyMine" type="switch" @update:modelValue="load">
				{{ t('bimcde', 'Assigned to me') }}
			</NcCheckboxRadioSwitch>
		</div>

		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading issues')" />
		<NcEmptyContent
			v-else-if="shown.length === 0"
			:name="t('bimcde', 'No issues')"
			:description="topics.length === 0 ? t('bimcde', 'Issues created in this project appear here.') : t('bimcde', 'No issue matches the filters.')" />

		<table v-else-if="view === 'list'" class="bimcde-table" data-cy="issue-list">
			<thead>
				<tr>
					<th>{{ t('bimcde', 'Number') }}</th>
					<th>{{ t('bimcde', 'Title') }}</th>
					<th>{{ t('bimcde', 'Status') }}</th>
					<th>{{ t('bimcde', 'Type') }}</th>
					<th>{{ t('bimcde', 'Priority') }}</th>
					<th>{{ t('bimcde', 'Assignee') }}</th>
					<th>{{ t('bimcde', 'Due date') }}</th>
				</tr>
			</thead>
			<tbody>
				<tr v-for="x in shown" :key="x.guid">
					<td>{{ x.server_assigned_id }}</td>
					<td>
						<RouterLink :to="{ name: 'issues', params: { id: project.id, guid: x.guid } }">
							{{ x.title }}
						</RouterLink>
					</td>
					<td>{{ statusLabel(x.topic_status) }}</td>
					<td>{{ typeLabel(x.topic_type) }}</td>
					<td>{{ priorityLabel(x.priority) }}</td>
					<td>{{ nameOf(x.assigned_to) }}</td>
					<td>{{ dueText(x) }}</td>
				</tr>
			</tbody>
		</table>

		<div v-else class="bimcde-board" data-cy="issue-board">
			<section
				v-for="col in columns"
				:key="col"
				class="bimcde-board__column"
				:aria-label="statusLabel(col)">
				<h4>{{ statusLabel(col) }} <span class="bimcde-muted">({{ byStatus(col).length }})</span></h4>
				<article v-for="x in byStatus(col)" :key="x.guid" class="bimcde-board__card">
					<RouterLink :to="{ name: 'issues', params: { id: project.id, guid: x.guid } }">
						<strong>{{ x.title }}</strong>
					</RouterLink>
					<p class="bimcde-muted">
						{{ x.server_assigned_id }} · {{ typeLabel(x.topic_type) }}
						<template v-if="x.priority">
							· {{ priorityLabel(x.priority) }}
						</template>
					</p>
					<p v-if="x.assigned_to" class="bimcde-muted">
						{{ nameOf(x.assigned_to) }}
					</p>
					<p v-if="x.due_date" :class="{ 'bimcde-overdue': overdue(x) }">
						{{ dueText(x) }}
					</p>
					<label v-if="canMove(x)" class="bimcde-board__move">
						<span class="hidden-visually">{{ t('bimcde', 'Move {title} to', { title: x.title }) }}</span>
						<select :value="x.topic_status" @change="move(x, ($event.target as HTMLSelectElement).value)">
							<option v-for="s in columns" :key="s" :value="s">
								{{ statusLabel(s) }}
							</option>
						</select>
					</label>
				</article>
			</section>
		</div>

		<NcModal
			v-if="guid"
			size="large"
			label-id="bimcde-issue-title"
			@close="closeDetail">
			<IssueDetail
				v-if="extensions"
				:project="project"
				:guid="guid"
				:extensions="extensions"
				:members="members"
				@changed="onChanged" />
		</NcModal>

		<NcDialog
			v-if="importing"
			:open="true"
			:name="t('bimcde', 'Import issues from a BCF file')"
			size="normal"
			@update:open="(v) => { if (!v) closeImport() }">
			<form
				v-if="!report"
				class="bimcde-form"
				data-cy="import-form"
				@submit.prevent="runImport">
				<NcNoteCard v-if="importError" type="error" :text="importError" />
				<label class="bimcde-date">
					<span>{{ t('bimcde', 'BCF file (.bcfzip)') }}</span>
					<input
						class="bimcde-file"
						type="file"
						accept=".bcfzip,.bcf,.zip,application/zip"
						data-cy="import-file"
						@change="onFile">
				</label>
				<fieldset class="bimcde-import__policy">
					<legend>{{ t('bimcde', 'If an issue already exists in this project') }}</legend>
					<NcCheckboxRadioSwitch
						v-model="importPolicy"
						type="radio"
						value="skip"
						name="import-policy">
						{{ t('bimcde', 'Skip it (keep what is here)') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="importPolicy"
						type="radio"
						value="overwrite"
						name="import-policy">
						{{ t('bimcde', 'Update its fields and add missing comments and viewpoints') }}
					</NcCheckboxRadioSwitch>
					<NcCheckboxRadioSwitch
						v-model="importPolicy"
						type="radio"
						value="duplicate"
						name="import-policy">
						{{ t('bimcde', 'Import it again as a new issue') }}
					</NcCheckboxRadioSwitch>
				</fieldset>
				<NcNoteCard type="info" :text="t('bimcde', 'Authors are matched to project participants by e-mail only when you manage the project or the e-mail is yours; otherwise the name from the file is kept as text.')" />
				<div class="bimcde-form__actions">
					<NcButton
						type="submit"
						variant="primary"
						:disabled="importBusy || !importFile"
						data-cy="import-run">
						{{ importBusy ? t('bimcde', 'Importing…') : t('bimcde', 'Import') }}
					</NcButton>
				</div>
			</form>
			<div v-else class="bimcde-import__report" data-cy="import-report">
				<NcNoteCard :type="report.counts.failed > 0 ? 'warning' : 'success'">
					{{ t('bimcde', 'BCF {version}: {topics} issue(s) read; {created} created, {updated} updated, {duplicated} imported again, {skipped} skipped, {denied} not allowed, {failed} failed. {comments} comment(s) and {viewpoints} viewpoint(s) added.', {
						version: report.version,
						topics: report.counts.topics,
						created: report.counts.created,
						updated: report.counts.updated,
						duplicated: report.counts.duplicated,
						skipped: report.counts.skipped,
						denied: report.counts.denied,
						failed: report.counts.failed,
						comments: report.counts.comments,
						viewpoints: report.counts.viewpoints,
					}) }}
				</NcNoteCard>
				<ul v-if="reportNotes.length > 0" class="bimcde-import__list">
					<li v-for="row in reportNotes" :key="row.guid">
						<strong>{{ row.title }}</strong> — {{ resultLabel(row.result) }}
						<ul>
							<li v-for="(n, i) in row.notes" :key="i">
								{{ n }}
							</li>
						</ul>
					</li>
				</ul>
				<template v-if="report.warnings.length > 0">
					<h4>{{ t('bimcde', 'Warnings') }}</h4>
					<ul class="bimcde-import__list">
						<li v-for="(w, i) in report.warnings" :key="i">
							{{ w }}
						</li>
					</ul>
				</template>
				<div class="bimcde-form__actions">
					<NcButton variant="primary" data-cy="import-close" @click="closeImport">
						{{ t('bimcde', 'Close') }}
					</NcButton>
				</div>
			</div>
		</NcDialog>

		<NcDialog
			v-if="creating"
			:open="true"
			:name="t('bimcde', 'New issue')"
			size="normal"
			@update:open="(v) => { if (!v) creating = false }">
			<form class="bimcde-form" data-cy="new-issue-form" @submit.prevent="create">
				<NcNoteCard v-if="createError" type="error" :text="createError" />
				<NcTextField
					v-model="form.title"
					:label="t('bimcde', 'Title')"
					maxlength="255"
					required />
				<NcTextArea v-model="form.description" :label="t('bimcde', 'Description')" rows="3" />
				<NcSelect
					v-model="form.type"
					:options="typeOptions"
					label="label"
					:inputLabel="t('bimcde', 'Type')"
					:clearable="false" />
				<NcSelect
					v-model="form.priority"
					:options="priorityOptions"
					label="label"
					:inputLabel="t('bimcde', 'Priority')" />
				<NcSelect
					v-model="form.assignee"
					:options="assignableOptions"
					label="label"
					:inputLabel="t('bimcde', 'Assignee')" />
				<label class="bimcde-date">
					<span>{{ t('bimcde', 'Due date') }}</span>
					<input v-model="form.due" type="date">
				</label>
				<div class="bimcde-form__actions">
					<NcButton type="submit" variant="primary" :disabled="saving || form.title.trim() === ''">
						{{ t('bimcde', 'Create issue') }}
					</NcButton>
				</div>
			</form>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Apontamentos": lista e quadro (kanban) com filtros, criação e o detalhe num modal (rota
 * `issues/:guid`). Quem só lê (papel `reader`) não vê a aba. O servidor decide cada permissão;
 * aqui só se escondem os botões do que o bloco `authorization` não permite.
 */
import type { Extensions, ImportPolicy, ImportReport, Topic } from '../services/bcf.ts'
import type { Member, Project } from '../types.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { getCanonicalLocale, t } from '@nextcloud/l10n'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcModal from '@nextcloud/vue/components/NcModal'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import IssueDetail from '../components/IssueDetail.vue'
import { api } from '../services/api.ts'
import { bcf, dateToApi } from '../services/bcf.ts'
import { priorityLabel, statusLabel, typeLabel } from '../services/issueLabels.ts'

interface Option { id: string, label: string }

const props = defineProps<{ project: Project }>()

const route = useRoute()
const router = useRouter()
const me = getCurrentUser()?.uid ?? ''

const view = ref<'list' | 'board'>(localStorage.getItem('bimcde.issues.view') === 'board' ? 'board' : 'list')
const topics = ref<Topic[]>([])
const extensions = ref<Extensions | null>(null)
const members = ref<Member[]>([])
const loading = ref(true)
const error = ref('')
const search = ref('')
const statusFilter = ref<Option | null>(null)
const assigneeFilter = ref<Option | null>(null)
const onlyMine = ref(false)
const creating = ref(false)
const exporting = ref(false)
const importing = ref(false)
const importBusy = ref(false)
const importError = ref('')
const importFile = ref<File | null>(null)
const importPolicy = ref<ImportPolicy>('skip')
const report = ref<ImportReport | null>(null)
const createError = ref('')
const saving = ref(false)
const form = reactive({ title: '', description: '', type: null as Option | null, priority: null as Option | null, assignee: null as Option | null, due: '' })

const guid = computed(() => (typeof route.params.guid === 'string' ? route.params.guid : ''))
const canCreate = computed(() => props.project.status === 'active' && props.project.roles.some((r) => r !== 'reader'))

const names = computed<Record<string, string>>(() => Object.fromEntries(members.value.filter((m) => m.principalType === 'user').map((m) => [m.principalId, m.displayName])))
// autor vindo de um .bcfzip sem conta correspondente fica como `bcf:<texto>`
const nameOf = (uid: string | null): string => (uid && names.value[uid]) || (uid ?? '').replace(/^bcf:/, '')

const statusOptions = computed<Option[]>(() => (extensions.value?.topic_status ?? []).map((c) => ({ id: c, label: statusLabel(c) })))
const typeOptions = computed<Option[]>(() => (extensions.value?.topic_type ?? []).map((c) => ({ id: c, label: typeLabel(c) })))
const priorityOptions = computed<Option[]>(() => (extensions.value?.priority ?? []).map((c) => ({ id: c, label: priorityLabel(c) })))
const assignableOptions = computed<Option[]>(() => {
	const seen = new Set<string>()
	return members.value
		.filter((m) => m.principalType === 'user' && m.endedAt === null && m.role !== 'reader' && !seen.has(m.principalId) && seen.add(m.principalId))
		.map((m) => ({ id: m.principalId, label: m.displayName }))
})
const assigneeOptions = assignableOptions

/** Colunas do quadro: a lista de status da obra, mais os status que só aparecem nos dados. */
const columns = computed<string[]>(() => {
	const list = [...(extensions.value?.topic_status ?? [])]
	for (const x of topics.value) {
		if (x.topic_status && !list.includes(x.topic_status)) {
			list.push(x.topic_status)
		}
	}
	return list
})

const shown = computed(() => {
	const q = search.value.trim().toLowerCase()
	return q === '' ? topics.value : topics.value.filter((x) => x.title.toLowerCase().includes(q) || x.server_assigned_id.toLowerCase().includes(q))
})
const byStatus = (status: string): Topic[] => shown.value.filter((x) => x.topic_status === status)
const canMove = (x: Topic): boolean => (x.authorization?.topic_actions ?? []).includes('update') && props.project.status === 'active'
const overdue = (x: Topic): boolean => x.due_date !== null && x.topic_status !== 'closed' && x.topic_status !== 'resolved' && new Date(x.due_date).getTime() < Date.now()
const dueText = (x: Topic): string => (x.due_date ? new Date(x.due_date).toLocaleDateString(getCanonicalLocale(), { dateStyle: 'medium', timeZone: 'UTC' }) : '')

/**
 *
 * @param v
 */
function setView(v: 'list' | 'board'): void {
	view.value = v
	localStorage.setItem('bimcde.issues.view', v)
}

/** Linhas do relatório que merecem leitura: tudo o que não foi criado sem ajustes. */
const reportNotes = computed(() => (report.value?.topics ?? []).filter((x) => x.result !== 'created' || (x.notes?.length ?? 0) > 0))

/**
 * Rótulo do resultado de um apontamento no relatório.
 *
 * @param result
 */
function resultLabel(result: string): string {
	switch (result) {
		case 'created': return t('bimcde', 'created')
		case 'updated': return t('bimcde', 'updated')
		case 'duplicated': return t('bimcde', 'imported as a new issue')
		case 'skipped': return t('bimcde', 'skipped (already exists)')
		case 'denied': return t('bimcde', 'not allowed')
		default: return t('bimcde', 'failed')
	}
}

/**
 *
 */
function openImport(): void {
	importing.value = true
	importError.value = ''
	importFile.value = null
	importPolicy.value = 'skip'
	report.value = null
}

/**
 * Fecha o diálogo e, se houve importação, recarrega a lista.
 */
async function closeImport(): Promise<void> {
	const done = report.value !== null
	importing.value = false
	report.value = null
	if (done) {
		await load()
	}
}

/**
 *
 * @param e
 */
function onFile(e: Event): void {
	importFile.value = (e.target as HTMLInputElement).files?.[0] ?? null
}

/**
 * Envia o arquivo escolhido e mostra o relatório.
 */
async function runImport(): Promise<void> {
	if (!importFile.value) {
		return
	}
	importBusy.value = true
	importError.value = ''
	try {
		report.value = await bcf.importZip(props.project.code, importFile.value, importPolicy.value)
	} catch (e) {
		importError.value = (e as Error).message
	} finally {
		importBusy.value = false
	}
}

/**
 * Exporta os apontamentos do filtro atual como `.bcfzip`.
 *
 * @param version versão do BCF-XML
 */
async function exportBcf(version: '3.0' | '2.1'): Promise<void> {
	exporting.value = true
	error.value = ''
	try {
		await bcf.exportZip(props.project.code, version, {
			status: statusFilter.value?.id,
			assignee: onlyMine.value ? me : assigneeFilter.value?.id,
		})
	} catch (e) {
		error.value = (e as Error).message
	} finally {
		exporting.value = false
	}
}

/**
 *
 */
async function load(): Promise<void> {
	loading.value = true
	error.value = ''
	try {
		topics.value = await bcf.topics(props.project.code, {
			status: statusFilter.value?.id,
			assignee: onlyMine.value ? me : assigneeFilter.value?.id,
		})
	} catch (e) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 *
 */
async function init(): Promise<void> {
	try {
		[extensions.value, members.value] = await Promise.all([bcf.extensions(props.project.code), api.members(props.project.id)])
	} catch (e) {
		error.value = (e as Error).message
	}
	await load()
}

/**
 *
 */
function openNew(): void {
	Object.assign(form, { title: '', description: '', priority: null, assignee: null, due: '', type: typeOptions.value[0] ?? null })
	createError.value = ''
	creating.value = true
}

/**
 *
 */
async function create(): Promise<void> {
	saving.value = true
	createError.value = ''
	try {
		const created = await bcf.createTopic(props.project.code, {
			title: form.title.trim(),
			description: form.description.trim() === '' ? null : form.description,
			topic_type: form.type?.id,
			priority: form.priority?.id ?? null,
			assigned_to: form.assignee?.id ?? null,
			due_date: dateToApi(form.due),
		})
		creating.value = false
		await load()
		await router.push({ name: 'issues', params: { id: props.project.id, guid: created.guid } })
	} catch (e) {
		createError.value = (e as Error).message
	} finally {
		saving.value = false
	}
}

/**
 * Muda o status direto no quadro (o mesmo PUT parcial do detalhe).
 *
 * @param x
 * @param status
 */
async function move(x: Topic, status: string): Promise<void> {
	error.value = ''
	try {
		await bcf.updateTopic(props.project.code, x.guid, { topic_status: status })
	} catch (e) {
		error.value = (e as Error).message
	}
	await load()
}

/**
 *
 */
function closeDetail(): void {
	void router.push({ name: 'issues', params: { id: props.project.id } })
}

/**
 *
 * @param x
 */
function onChanged(x: Topic | null): void {
	if (x === null) {
		closeDetail()
	}
	void load()
}

onMounted(init)
watch(() => props.project.code, init)
</script>

<style scoped>
.bimcde-issues__header {
	display: flex;
	align-items: center;
	gap: 12px;
	flex-wrap: wrap;
}

.bimcde-issues__header h3 {
	flex: 1;
	margin: 0;
}

.bimcde-issues__view,
.bimcde-issues__export {
	display: flex;
	gap: 4px;
}

.bimcde-import__policy {
	border: 0;
	margin: 0;
	padding: 0;
}

.bimcde-import__list {
	padding-inline-start: 20px;
	margin: 8px 0;
}

.bimcde-issues__filters {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
	gap: 12px;
	align-items: end;
	margin: 12px 0;
}

/* sem isso o NcSelect (largura mínima própria) invade a coluna do vizinho */
.bimcde-issues__filters > *,
.bimcde-issues__filters :deep(.v-select) {
	min-width: 0;
	width: 100%;
}

.bimcde-board {
	display: grid;
	grid-auto-flow: column;
	grid-auto-columns: minmax(240px, 1fr);
	gap: 12px;
	overflow-x: auto;
	padding-bottom: 8px;
}

.bimcde-board__column {
	background: var(--color-background-dark);
	border-radius: var(--border-radius-large, 8px);
	padding: 8px;
	display: flex;
	flex-direction: column;
	gap: 8px;
	min-height: 120px;
}

.bimcde-board__column h4 {
	margin: 0;
}

.bimcde-board__card {
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large, 8px);
	padding: 8px;
}

.bimcde-board__card p {
	margin: 2px 0;
}

.bimcde-overdue {
	color: var(--color-error-text);
}
</style>
