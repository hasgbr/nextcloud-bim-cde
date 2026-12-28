<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<div class="bimcde-issue">
		<span id="bimcde-issue-title" class="hidden-visually">{{ t('bimcde', 'Issue') }}</span>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="!topic && !error" :name="t('bimcde', 'Loading issue')" />
		<template v-else-if="topic">
			<header class="bimcde-issue__header">
				<span class="bimcde-muted">{{ topic.server_assigned_id }}</span>
				<h3>{{ topic.title }}</h3>
				<p class="bimcde-muted">
					{{ t('bimcde', 'Created by {user} on {date}', { user: nameOf(topic.creation_author), date: dateTime(topic.creation_date) }) }}
				</p>
			</header>

			<form class="bimcde-form bimcde-issue__fields" @submit.prevent="save">
				<NcTextField
					v-if="canEditAll"
					v-model="draft.title"
					:label="t('bimcde', 'Title')"
					maxlength="255" />
				<NcSelect
					v-model="draft.status"
					:options="statusOptions"
					label="label"
					:inputLabel="t('bimcde', 'Status')"
					:disabled="!canChangeStatus"
					:clearable="false" />
				<NcSelect
					v-model="draft.type"
					:options="typeOptions"
					label="label"
					:inputLabel="t('bimcde', 'Type')"
					:disabled="!canEditAll"
					:clearable="false" />
				<NcSelect
					v-model="draft.priority"
					:options="priorityOptions"
					label="label"
					:inputLabel="t('bimcde', 'Priority')"
					:disabled="!canEditAll" />
				<NcSelect
					v-model="draft.assignee"
					:options="assigneeOptions"
					label="label"
					:inputLabel="t('bimcde', 'Assignee')"
					:disabled="!canEditAll" />
				<label class="bimcde-date">
					<span>{{ t('bimcde', 'Due date') }}</span>
					<input v-model="draft.due" type="date" :disabled="!canEditAll">
				</label>
				<NcTextArea
					v-if="canEditAll || draft.description !== ''"
					v-model="draft.description"
					:label="t('bimcde', 'Description')"
					:disabled="!canEditAll"
					rows="4" />
				<p v-if="topic.labels.length > 0" class="bimcde-issue__labels">
					<span v-for="l in topic.labels" :key="l" class="bimcde-chip">{{ l }}</span>
				</p>
				<div v-if="canChangeStatus || canEditAll" class="bimcde-form__actions">
					<NcButton type="submit" variant="primary" :disabled="saving || !dirty">
						{{ t('bimcde', 'Save changes') }}
					</NcButton>
					<NcButton
						v-if="canDelete"
						variant="error"
						:disabled="saving"
						@click="confirmDelete = true">
						{{ t('bimcde', 'Delete issue') }}
					</NcButton>
				</div>
			</form>

			<section v-if="viewpoints.length > 0" class="bimcde-issue__viewpoints">
				<h4>{{ t('bimcde', 'Viewpoints') }}</h4>
				<ul>
					<li v-for="v in viewpoints" :key="v.guid">
						<component
							:is="viewerLink(v) ? 'a' : 'span'"
							:href="viewerLink(v) || undefined"
							:title="viewerLink(v) ? t('bimcde', 'Open in the viewer') : undefined"
							data-cy="viewpoint">
							<img
								v-if="v.snapshot"
								:src="snapshotUrl(v.guid)"
								:alt="t('bimcde', 'Snapshot of the viewpoint by {user}', { user: nameOf(v.author) })"
								loading="lazy">
							<span v-else class="bimcde-muted">{{ v.kind === 'pdf' ? t('bimcde', 'PDF markup') : t('bimcde', '3D viewpoint') }}</span>
						</component>
					</li>
				</ul>
			</section>

			<section class="bimcde-issue__comments">
				<h4>{{ n('bimcde', '%n comment', '%n comments', comments.length) }}</h4>
				<ul>
					<li v-for="c in comments" :key="c.guid" data-cy="comment">
						<p class="bimcde-muted">
							<strong>{{ nameOf(c.author) }}</strong> · {{ dateTime(c.date) }}
							<template v-if="c.modified_date">
								· {{ t('bimcde', 'edited') }}
							</template>
						</p>
						<template v-if="editing === c.guid">
							<NcTextArea v-model="editText" :label="t('bimcde', 'Comment')" rows="3" />
							<div class="bimcde-form__actions">
								<NcButton variant="primary" :disabled="saving || editText.trim() === ''" @click="saveComment(c)">
									{{ t('bimcde', 'Save') }}
								</NcButton>
								<NcButton @click="editing = ''">
									{{ t('bimcde', 'Cancel') }}
								</NcButton>
							</div>
						</template>
						<CommentText v-else :text="c.comment" :names="names" />
						<p v-if="editing !== c.guid" class="bimcde-issue__comment-actions">
							<NcButton v-if="c.authorization?.comment_actions.includes('update')" variant="tertiary" @click="startEdit(c)">
								{{ t('bimcde', 'Edit') }}
							</NcButton>
							<NcButton v-if="c.authorization?.comment_actions.includes('delete')" variant="tertiary" @click="removeComment(c)">
								{{ t('bimcde', 'Delete') }}
							</NcButton>
						</p>
					</li>
				</ul>
				<form v-if="canComment" class="bimcde-issue__new-comment" @submit.prevent="addComment">
					<NcRichContenteditable
						v-model="newComment"
						:label="t('bimcde', 'Add a comment (use @ to mention someone)')"
						:placeholder="t('bimcde', 'Write a comment')"
						:autoComplete="mentionSearch"
						:userData="userData"
						:maxlength="10000"
						:multiline="true"
						:emojiAutocomplete="false"
						:linkAutocomplete="false"
						@submit="addComment" />
					<div class="bimcde-form__actions">
						<NcButton type="submit" variant="primary" :disabled="saving || newComment.trim() === ''">
							{{ t('bimcde', 'Post comment') }}
						</NcButton>
					</div>
				</form>
			</section>

			<details class="bimcde-issue__history">
				<summary>{{ t('bimcde', 'History') }}</summary>
				<ul>
					<li v-for="(e, i) in events" :key="i">
						{{ dateTime(e.date) }} · {{ nameOf(e.author) }} {{ eventLabel(e.type) }}
						<template v-if="e.type === 'status_updated' && isFromTo(e.value)">
							({{ statusLabel(e.value.from) }} → {{ statusLabel(e.value.to) }})
						</template>
					</li>
				</ul>
			</details>

			<NcDialog
				v-if="confirmDelete"
				:open="true"
				:name="t('bimcde', 'Delete issue')"
				:buttons="deleteButtons"
				@update:open="(v) => { if (!v) confirmDelete = false }">
				<p>{{ t('bimcde', 'The issue, its comments and its viewpoints will be deleted. This cannot be undone.') }}</p>
			</NcDialog>
		</template>
	</div>
</template>

<script setup lang="ts">
/**
 * Detalhe de um apontamento: campos editáveis conforme o papel (o servidor é quem decide; a
 * interface só esconde o que não se pode fazer), pontos de vista, comentários com menções e histórico.
 */
import type { Extensions, IssueViewpoint, Topic, TopicComment, TopicEvent } from '../services/bcf.ts'
import type { Member, Project } from '../types.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { getCanonicalLocale, n, t } from '@nextcloud/l10n'
import { generateUrl } from '@nextcloud/router'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcRichContenteditable from '@nextcloud/vue/components/NcRichContenteditable'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import CommentText from './CommentText.vue'
import { viewerPath } from '../files/viewerEntry.ts'
import { bcf, dateFromApi, dateToApi } from '../services/bcf.ts'
import { eventLabel, priorityLabel, statusLabel, typeLabel } from '../services/issueLabels.ts'
import { decodeEditorText } from '../services/mentions.ts'

const props = defineProps<{
	project: Project
	guid: string
	extensions: Extensions
	members: Member[]
}>()
const emit = defineEmits<{ changed: [topic: Topic | null] }>()

const me = getCurrentUser()?.uid ?? ''
const topic = ref<Topic | null>(null)
const comments = ref<TopicComment[]>([])
const events = ref<TopicEvent[]>([])
const viewpoints = ref<IssueViewpoint[]>([])
const error = ref('')
const saving = ref(false)
const newComment = ref('')
const editing = ref('')
const editText = ref('')
const confirmDelete = ref(false)
const draft = reactive({ title: '', status: null as Option | null, type: null as Option | null, priority: null as Option | null, assignee: null as Option | null, due: '', description: '' })

interface Option { id: string, label: string }

/** Nomes de exibição das contas que participam da obra (id → nome). */
const names = computed<Record<string, string>>(() => {
	const out: Record<string, string> = {}
	for (const m of props.members) {
		if (m.principalType === 'user') {
			out[m.principalId] = m.displayName
		}
	}
	return out
})
// autor vindo de um .bcfzip sem conta correspondente fica como `bcf:<texto>`
const nameOf = (uid: string | null): string => (uid && names.value[uid]) || (uid ?? '').replace(/^bcf:/, '')

const statusOptions = computed<Option[]>(() => withCurrent(props.extensions.topic_status, topic.value?.topic_status ?? null, statusLabel))
const typeOptions = computed<Option[]>(() => withCurrent(props.extensions.topic_type, topic.value?.topic_type ?? null, typeLabel))
const priorityOptions = computed<Option[]>(() => withCurrent(props.extensions.priority, topic.value?.priority ?? null, priorityLabel))
const assigneeOptions = computed<Option[]>(() => assignable(props.members, topic.value?.assigned_to ?? null))

/**
 * Opções de uma lista da obra; o valor atual entra mesmo que o administrador o tenha tirado da lista.
 *
 * @param list
 * @param current
 * @param label
 */
function withCurrent(list: string[], current: string | null, label: (c: string) => string): Option[] {
	const codes = current && !list.includes(current) ? [current, ...list] : list
	return codes.map((c) => ({ id: c, label: label(c) }))
}

/**
 * Contas que podem ser responsáveis: participantes ativos que não são só leitores.
 *
 * @param members
 * @param current
 */
function assignable(members: Member[], current: string | null): Option[] {
	const seen = new Set<string>()
	const out: Option[] = []
	for (const m of members) {
		if (m.principalType === 'user' && m.endedAt === null && m.role !== 'reader' && !seen.has(m.principalId)) {
			seen.add(m.principalId)
			out.push({ id: m.principalId, label: m.displayName })
		}
	}
	if (current && !seen.has(current)) {
		out.unshift({ id: current, label: current })
	}
	return out
}

const actions = computed(() => topic.value?.authorization?.topic_actions ?? [])
const isManager = computed(() => props.project.roles.some((r) => r === 'admin' || r === 'lead'))
/** Autor, líder e administrador editam tudo; o responsável só muda o status (o servidor confere). */
const canEditAll = computed(() => actions.value.includes('update') && (isManager.value || topic.value?.creation_author === me))
const canChangeStatus = computed(() => actions.value.includes('update'))
const canComment = computed(() => actions.value.includes('createComment') && props.project.status === 'active')
const canDelete = computed(() => props.project.roles.includes('admin'))

const dirty = computed(() => {
	const x = topic.value
	return x !== null && (
		draft.title !== x.title
		|| draft.status?.id !== x.topic_status
		|| draft.type?.id !== x.topic_type
		|| (draft.priority?.id ?? null) !== x.priority
		|| (draft.assignee?.id ?? null) !== x.assigned_to
		|| draft.due !== dateFromApi(x.due_date)
		|| draft.description !== (x.description ?? '')
	)
})

const deleteButtons = computed(() => [
	{ label: t('bimcde', 'Cancel'), callback: () => { confirmDelete.value = false } },
	{ label: t('bimcde', 'Delete issue'), variant: 'error' as const, callback: () => { void remove() } },
])

/**
 * Sugestões de menção: participantes ativos da obra (o servidor não restringe o texto; é só atalho).
 *
 * @param search
 * @param callback
 */
function mentionSearch(search: string, callback: (results: unknown[]) => void): void {
	const q = search.toLowerCase()
	callback(props.members
		.filter((m) => m.principalType === 'user' && m.endedAt === null && (m.principalId.toLowerCase().includes(q) || m.displayName.toLowerCase().includes(q)))
		.slice(0, 8)
		.map((m) => ({ id: m.principalId, label: m.displayName, source: 'users', icon: 'icon-user' })))
}
const userData = computed(() => Object.fromEntries(Object.entries(names.value).map(([id, label]) => [id, { id, label, source: 'users', icon: 'icon-user' }])))

/**
 *
 * @param v
 */
function isFromTo(v: unknown): v is { from: string, to: string } {
	return typeof v === 'object' && v !== null && 'from' in v && 'to' in v
}

/**
 *
 * @param iso
 */
function dateTime(iso: string): string {
	return new Date(iso).toLocaleString(getCanonicalLocale(), { dateStyle: 'medium', timeStyle: 'short' })
}

/**
 * Link para abrir um ponto de vista no visualizador: o 3D precisa de um modelo IFC do apontamento
 * que o usuário enxergue; a marcação de PDF, do próprio PDF (senão não há onde reproduzi-los).
 *
 * @param v ponto de vista
 * @return a URL, ou '' se não há como abrir
 */
function viewerLink(v: IssueViewpoint): string {
	if (v.kind === 'pdf') {
		// a marcação só traz o arquivo se o usuário enxerga o PDF
		const fileId = (v.pdf_markup as { file_id?: number | null } | undefined)?.file_id
		return typeof fileId === 'number' ? generateUrl(viewerPath([fileId], props.project.code, { topic: props.guid, viewpoint: v.guid })) : ''
	}
	const models = (topic.value?.files ?? []).filter((f) => f.file_id !== null && f.visible && /\.ifc$/i.test(f.filename ?? ''))
	if (models.length === 0) {
		return ''
	}
	return generateUrl(viewerPath(models.map((f) => f.file_id as number), props.project.code, { topic: props.guid, viewpoint: v.guid }))
}
const snapshotUrl = (viewpointGuid: string): string => bcf.snapshotUrl(props.project.code, props.guid, viewpointGuid)

/**
 *
 * @param x
 */
function fill(x: Topic): void {
	draft.title = x.title
	draft.status = statusOptions.value.find((o) => o.id === x.topic_status) ?? null
	draft.type = typeOptions.value.find((o) => o.id === x.topic_type) ?? null
	draft.priority = priorityOptions.value.find((o) => o.id === x.priority) ?? null
	draft.assignee = assigneeOptions.value.find((o) => o.id === x.assigned_to) ?? null
	draft.due = dateFromApi(x.due_date)
	draft.description = x.description ?? ''
}

/**
 *
 */
async function load(): Promise<void> {
	error.value = ''
	topic.value = null
	try {
		const code = props.project.code
		const x = await bcf.topic(code, props.guid)
		topic.value = x
		fill(x)
		;[comments.value, events.value, viewpoints.value] = await Promise.all([bcf.comments(code, props.guid), bcf.events(code, props.guid), bcf.viewpoints(code, props.guid)])
	} catch (e) {
		error.value = (e as Error).message
	}
}

/**
 *
 * @param work
 */
async function guarded(work: () => Promise<void>): Promise<void> {
	saving.value = true
	error.value = ''
	try {
		await work()
	} catch (e) {
		error.value = (e as Error).message
	} finally {
		saving.value = false
	}
}

/** Envia só o que mudou (o servidor julga a permissão sobre os campos alterados). */
async function save(): Promise<void> {
	const x = topic.value
	if (!x) {
		return
	}
	const body: Record<string, unknown> = {}
	if (draft.title !== x.title) {
		body.title = draft.title
	}
	if (draft.status && draft.status.id !== x.topic_status) {
		body.topic_status = draft.status.id
	}
	if (draft.type && draft.type.id !== x.topic_type) {
		body.topic_type = draft.type.id
	}
	if ((draft.priority?.id ?? null) !== x.priority) {
		body.priority = draft.priority?.id ?? null
	}
	if ((draft.assignee?.id ?? null) !== x.assigned_to) {
		body.assigned_to = draft.assignee?.id ?? null
	}
	if (draft.due !== dateFromApi(x.due_date)) {
		body.due_date = dateToApi(draft.due)
	}
	if (draft.description !== (x.description ?? '')) {
		body.description = draft.description
	}
	await guarded(async () => {
		const updated = await bcf.updateTopic(props.project.code, props.guid, body)
		topic.value = { ...updated }
		fill(updated)
		events.value = await bcf.events(props.project.code, props.guid)
		emit('changed', updated)
	})
}

/**
 *
 */
async function addComment(): Promise<void> {
	const text = decodeEditorText(newComment.value).trim()
	if (text === '') {
		return
	}
	await guarded(async () => {
		await bcf.addComment(props.project.code, props.guid, text)
		newComment.value = ''
		comments.value = await bcf.comments(props.project.code, props.guid)
		events.value = await bcf.events(props.project.code, props.guid)
	})
}

/**
 *
 * @param c
 */
function startEdit(c: TopicComment): void {
	editing.value = c.guid
	editText.value = c.comment
}

/**
 *
 * @param c
 */
async function saveComment(c: TopicComment): Promise<void> {
	await guarded(async () => {
		await bcf.updateComment(props.project.code, props.guid, c.guid, editText.value.trim())
		editing.value = ''
		comments.value = await bcf.comments(props.project.code, props.guid)
	})
}

/**
 *
 * @param c
 */
async function removeComment(c: TopicComment): Promise<void> {
	await guarded(async () => {
		await bcf.deleteComment(props.project.code, props.guid, c.guid)
		comments.value = await bcf.comments(props.project.code, props.guid)
	})
}

/**
 *
 */
async function remove(): Promise<void> {
	confirmDelete.value = false
	await guarded(async () => {
		await bcf.deleteTopic(props.project.code, props.guid)
		emit('changed', null)
	})
}

onMounted(load)
watch(() => props.guid, load)
</script>

<style scoped>
.bimcde-issue {
	padding: 16px;
	display: flex;
	flex-direction: column;
	gap: 12px;
	max-width: 760px;
}

.bimcde-issue__fields {
	display: grid;
	grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
	gap: 12px;
}

/* o NcSelect tem largura mínima própria e invadia a coluna vizinha */
.bimcde-issue__fields > *,
.bimcde-issue__fields :deep(.v-select.select) {
	min-width: 0;
	width: 100%;
	max-width: none;
}

.bimcde-issue__fields > :is(.bimcde-form__actions, p, :deep(.textarea)) {
	grid-column: 1 / -1;
}

.bimcde-chip {
	display: inline-block;
	background: var(--color-background-dark);
	border-radius: var(--border-radius-pill, 16px);
	padding: 0 10px;
	margin-inline-end: 4px;
}

.bimcde-issue ul {
	list-style: none;
	margin: 0;
	padding: 0;
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.bimcde-issue__viewpoints ul {
	flex-direction: row;
	flex-wrap: wrap;
}

.bimcde-issue__viewpoints img {
	max-width: 180px;
	max-height: 120px;
	border-radius: var(--border-radius-large, 8px);
	border: 1px solid var(--color-border);
}

.bimcde-issue__comment-actions {
	margin: 0;
}
</style>
