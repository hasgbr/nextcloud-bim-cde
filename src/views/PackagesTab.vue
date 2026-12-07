<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Delivery packages') }}</h3>
		<p class="bimcde-muted">
			{{ t('bimcde', 'A package groups shared containers for one delivery. The lead supplier authorizes the whole package and the appointing party accepts it: accepting publishes every item (a new published revision), rejecting sends the package back and nothing is published.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<div v-if="canCreate" class="bimcde-packages__actions">
			<NcButton variant="primary" data-cy="package-new" @click="startEdit(null)">
				{{ t('bimcde', 'New package') }}
			</NcButton>
		</div>
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading')" />
		<NcEmptyContent v-else-if="items.length === 0" :name="t('bimcde', 'No delivery packages yet')" />
		<article
			v-for="p in items"
			v-else
			:key="p.id"
			class="bimcde-packages__card"
			data-cy="package-card">
			<header>
				<strong>{{ p.title }}</strong>
				<span v-if="p.milestone" class="bimcde-muted"> · {{ p.milestone }}</span>
				<span class="bimcde-packages__status" data-cy="package-status">
					<NcLoadingIcon v-if="p.status === 'accepting'" :size="16" />
					{{ packageStatusLabel(p.status) }}
				</span>
			</header>
			<table class="bimcde-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Container') }}</th>
						<th>{{ t('bimcde', 'Team') }}</th>
						<th>{{ t('bimcde', 'Shared revision') }}</th>
						<th>{{ t('bimcde', 'Published revision') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="i in p.items" :key="i.id">
						<td>
							<code>{{ i.containerName }}</code>
							<br><span v-if="i.title" class="bimcde-muted">{{ i.title }}</span>
						</td>
						<td>{{ i.teamCode }}</td>
						<td>{{ i.revCode ?? '—' }}</td>
						<td>{{ i.publishedCode ?? '—' }}</td>
					</tr>
				</tbody>
			</table>
			<p v-if="p.authorizedByName" class="bimcde-muted">
				{{ t('bimcde', 'Authorized by {name}', { name: p.authorizedByName }) }}<template v-if="p.authorizeComment">
					: {{ p.authorizeComment }}
				</template>
			</p>
			<p v-if="p.status === 'rejected'" class="bimcde-muted" data-cy="package-rejection">
				{{ t('bimcde', 'Rejected by {name}', { name: p.decidedByName ?? '—' }) }}<template v-if="p.decisionComment">
					: {{ p.decisionComment }}
				</template>
			</p>
			<p v-else-if="p.status === 'accepted'" class="bimcde-muted">
				{{ t('bimcde', 'Accepted by {name}', { name: p.decidedByName ?? '—' }) }}
			</p>
			<NcNoteCard v-if="p.error" type="warning" :text="p.error" />
			<footer>
				<NcButton v-if="p.actions.report" data-cy="package-report" @click="download(p)">
					{{ t('bimcde', 'Download report (PDF)') }}
				</NcButton>
				<NcButton v-if="p.actions.edit" @click="startEdit(p)">
					{{ t('bimcde', 'Edit') }}
				</NcButton>
				<NcButton
					v-if="p.actions.submit"
					variant="primary"
					data-cy="package-submit"
					@click="run(() => packagesApi.submit(project.id, p.id))">
					{{ t('bimcde', 'Submit for authorization') }}
				</NcButton>
				<NcButton
					v-if="p.actions.authorize"
					variant="primary"
					data-cy="package-authorize"
					@click="startDecide('authorize', p)">
					{{ t('bimcde', 'Authorize') }}
				</NcButton>
				<NcButton
					v-if="p.actions.accept"
					variant="primary"
					data-cy="package-accept"
					@click="startDecide('accept', p)">
					{{ t('bimcde', 'Accept and publish') }}
				</NcButton>
				<NcButton v-if="p.actions.reject" data-cy="package-reject" @click="startDecide('reject', p)">
					{{ t('bimcde', 'Reject') }}
				</NcButton>
				<NcButton v-if="p.actions.delete" @click="run(() => packagesApi.remove(project.id, p.id))">
					{{ t('bimcde', 'Delete draft') }}
				</NcButton>
			</footer>
		</article>

		<NcDialog
			v-if="editing"
			:name="editing.id === null ? t('bimcde', 'New package') : t('bimcde', 'Edit package')"
			size="normal"
			@closing="editing = null">
			<NcTextField v-model="editing.title" :label="t('bimcde', 'Title')" data-cy="package-title" />
			<NcTextField v-model="editing.milestone" :label="t('bimcde', 'Milestone (optional)')" />
			<p>{{ t('bimcde', 'Containers in the package') }}</p>
			<p v-if="choices.length === 0" class="bimcde-muted">
				{{ t('bimcde', 'No shared container is available for a package.') }}
			</p>
			<NcCheckboxRadioSwitch
				v-for="c in choices"
				:key="c.id"
				v-model="editing.ids"
				:value="String(c.id)"
				type="checkbox"
				data-cy="package-choice">
				<code>{{ c.containerId }}</code> <span v-if="c.title" class="bimcde-muted">{{ c.title }}</span>
			</NcCheckboxRadioSwitch>
			<template #actions>
				<NcButton @click="editing = null">
					{{ t('bimcde', 'Close') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="busy || editing.title.trim() === '' || editing.ids.length === 0"
					data-cy="package-save"
					@click="save">
					{{ t('bimcde', 'Save') }}
				</NcButton>
			</template>
		</NcDialog>

		<NcDialog
			v-if="deciding"
			:name="decisionTitle"
			size="normal"
			@closing="deciding = null">
			<p><strong>{{ deciding.pkg.title }}</strong></p>
			<NcTextField
				v-model="comment"
				:label="deciding.mode === 'reject' ? t('bimcde', 'Reason (required)') : t('bimcde', 'Comment (optional)')"
				data-cy="package-comment" />
			<template #actions>
				<NcButton @click="deciding = null">
					{{ t('bimcde', 'Close') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="busy || (deciding.mode === 'reject' && comment.trim() === '')"
					data-cy="package-confirm"
					@click="decide">
					{{ decisionTitle }}
				</NcButton>
			</template>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Pacotes": montagem do rascunho (líder de equipe, coordenação ou administração), envio, autorização
 * pela parte fornecedora líder e aceitação pela parte requerente. O pacote é decidido por inteiro; com
 * muitos itens a publicação roda em segundo plano e a lista acompanha até terminar.
 */
import type { DeliveryPackage } from '../services/packages.ts'
import type { ContainerItem } from '../services/reviews.ts'
import type { Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { downloadFile } from '../services/api.ts'
import { hasProcessing, packagesApi, packageStatusLabel } from '../services/packages.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const items = ref<DeliveryPackage[]>([])
const candidates = ref<ContainerItem[]>([])
const loading = ref(true)
const error = ref('')
const busy = ref(false)
const editing = ref<{ id: number | null, title: string, milestone: string, ids: string[] } | null>(null)
const deciding = ref<{ mode: 'authorize' | 'accept' | 'reject', pkg: DeliveryPackage } | null>(null)
const comment = ref('')
let timer: ReturnType<typeof setInterval> | undefined

/** Quem monta pacotes (o servidor confere de novo, inclusive a equipe do líder). */
const canCreate = computed(() => props.project.status === 'active' && props.project.roles.some((r) => ['admin', 'lead', 'team_lead'].includes(r)))

const decisionTitle = computed(() => {
	switch (deciding.value?.mode) {
		case 'authorize': return t('bimcde', 'Authorize')
		case 'accept': return t('bimcde', 'Accept and publish')
		default: return t('bimcde', 'Reject')
	}
})

/** Contêineres que o rascunho em edição pode usar: os livres e os que ele já tem. */
const choices = computed(() => {
	const own = items.value.find((p) => p.id === editing.value?.id)
	const mine = (own?.items ?? []).map((i) => ({ id: i.containerId, containerId: i.containerName ?? '', title: i.title }) as ContainerItem)
	return [...mine, ...candidates.value.filter((c) => !mine.some((m) => m.id === c.id))]
})

/** Lê pacotes e candidatos. */
async function load(): Promise<void> {
	try {
		const out = await packagesApi.list(props.project.id)
		items.value = out.items
		candidates.value = out.candidates
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 * Executa uma ação sobre um pacote e relê a lista.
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

/**
 * Abre o diálogo de criação ou edição.
 *
 * @param p rascunho a editar; nulo cria um novo
 */
function startEdit(p: DeliveryPackage | null): void {
	editing.value = {
		id: p?.id ?? null,
		title: p?.title ?? '',
		milestone: p?.milestone ?? '',
		ids: (p?.items ?? []).map((i) => String(i.containerId)),
	}
}

/** Grava o rascunho. */
async function save(): Promise<void> {
	if (!editing.value) {
		return
	}
	const { id, title, milestone, ids } = editing.value
	const containerIds = ids.map(Number)
	editing.value = null
	await run(() => id === null
		? packagesApi.create(props.project.id, title.trim(), milestone.trim(), containerIds)
		: packagesApi.update(props.project.id, id, title.trim(), milestone.trim(), containerIds))
}

/**
 * Abre o diálogo de uma decisão.
 *
 * @param mode decisão
 * @param pkg pacote
 */
function startDecide(mode: 'authorize' | 'accept' | 'reject', pkg: DeliveryPackage): void {
	comment.value = ''
	deciding.value = { mode, pkg }
}

/**
 * Baixa o relatório do pacote (a rota exige o token CSRF: não dá para usar um link direto).
 *
 * @param p pacote
 */
async function download(p: DeliveryPackage): Promise<void> {
	try {
		await downloadFile(packagesApi.transmittalUrl(props.project.id, p.id), `package-${p.id}.pdf`)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/** Confirma a decisão aberta. */
async function decide(): Promise<void> {
	if (!deciding.value) {
		return
	}
	const { mode, pkg } = deciding.value
	const text = comment.value
	const done = decisionTitle.value // antes de fechar o diálogo: o título depende dele
	deciding.value = null
	await run(async () => {
		if (mode === 'authorize') {
			await packagesApi.authorize(props.project.id, pkg.id, text)
		} else if (mode === 'accept') {
			await packagesApi.accept(props.project.id, pkg.id, text)
		} else {
			await packagesApi.reject(props.project.id, pkg.id, text)
		}
		showSuccess(done)
	})
}

onMounted(() => {
	load()
	// a publicação de pacotes grandes roda em segundo plano: acompanha enquanto houver algo em andamento
	timer = setInterval(() => {
		if (hasProcessing(items.value)) {
			load()
		}
	}, 5000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<style scoped>
.bimcde-packages__actions {
	margin-block: calc(2 * var(--default-grid-baseline));
}

.bimcde-packages__card {
	border: 1px solid var(--color-border);
	border-radius: var(--border-radius-large);
	padding: calc(3 * var(--default-grid-baseline));
	margin-block: calc(3 * var(--default-grid-baseline));
}

.bimcde-packages__card header {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	align-items: center;
}

.bimcde-packages__status {
	margin-inline-start: auto;
	font-weight: bold;
}

.bimcde-packages__card footer {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	align-items: center;
	margin-block-start: calc(2 * var(--default-grid-baseline));
}
</style>
