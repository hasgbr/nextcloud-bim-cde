<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Reviews') }}</h3>
		<p class="bimcde-muted">
			{{ t('bimcde', 'A file sent for review is frozen: the team leader reviews exactly the content that was sent, even if the file is edited afterwards. Approving shares it (a new revision); rejecting sends it back to work in progress with the reason.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading')" />
		<NcEmptyContent v-else-if="items.length === 0" :name="t('bimcde', 'Nothing waiting for review')" />
		<table v-else class="bimcde-table" data-cy="review-list">
			<thead>
				<tr>
					<th>{{ t('bimcde', 'Container') }}</th>
					<th>{{ t('bimcde', 'Team') }}</th>
					<th>{{ t('bimcde', 'Becomes') }}</th>
					<th>{{ t('bimcde', 'Sent by') }}</th>
					<th>{{ t('bimcde', 'Status') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="r in items" :key="r.id" data-cy="review-row">
					<td>
						<code>{{ r.containerCode }}</code>
						<br><span v-if="r.title" class="bimcde-muted">{{ r.title }}</span>
					</td>
					<td>{{ r.teamCode }}</td>
					<td>{{ r.targetCode }}</td>
					<td>{{ r.submittedBy }}</td>
					<td>
						<NcLoadingIcon v-if="r.processing" :size="16" />
						{{ reviewStatusLabel(r.status) }}
						<br><span v-if="r.error" class="bimcde-muted">{{ r.error }}</span>
					</td>
					<td>
						<NcButton v-if="r.canView" data-cy="review-download" @click="download(r)">
							{{ t('bimcde', 'Download') }}
						</NcButton>
						<NcButton
							v-if="r.canApprove"
							variant="primary"
							data-cy="review-approve"
							@click="startApprove(r)">
							{{ t('bimcde', 'Approve') }}
						</NcButton>
						<NcButton v-if="r.canReject" data-cy="review-reject" @click="startReject(r)">
							{{ t('bimcde', 'Reject') }}
						</NcButton>
						<NcButton v-if="r.canCancel" data-cy="review-cancel" @click="cancel(r)">
							{{ t('bimcde', 'Cancel request') }}
						</NcButton>
						<span v-if="r.status === 'pending' && !r.canApprove && r.canReject" class="bimcde-muted">
							{{ t('bimcde', 'You sent this file: another leader has to approve it.') }}
						</span>
					</td>
				</tr>
			</tbody>
		</table>

		<div v-if="isAdmin" class="bimcde-reviews__settings">
			<NcCheckboxRadioSwitch :modelValue="selfApproval" data-cy="self-approval" @update:modelValue="setSelfApproval">
				{{ t('bimcde', 'Allow the author of a submission to approve it (recorded in the audit trail)') }}
			</NcCheckboxRadioSwitch>
			<ChecklistSettings :projectId="project.id" @saved="loadChecklist" />
		</div>

		<h3>{{ t('bimcde', 'Containers') }}</h3>
		<NcEmptyContent v-if="containers.length === 0" :name="t('bimcde', 'No containers yet')" />
		<table v-else class="bimcde-table" data-cy="container-list">
			<thead>
				<tr>
					<th>{{ t('bimcde', 'Container') }}</th>
					<th>{{ t('bimcde', 'State') }}</th>
					<th />
				</tr>
			</thead>
			<tbody>
				<tr v-for="c in containers" :key="c.id">
					<td>
						<code>{{ c.containerId }}</code>
						<br><span v-if="c.title" class="bimcde-muted">{{ c.title }}</span>
					</td>
					<td>{{ c.label }}</td>
					<td>
						<NcButton v-if="c.state === 'shared' && isLeader" @click="withdraw(c)">
							{{ t('bimcde', 'Take back to work in progress') }}
						</NcButton>
					</td>
				</tr>
			</tbody>
		</table>

		<NcDialog
			v-if="deciding"
			:name="deciding.mode === 'approve' ? t('bimcde', 'Approve for sharing') : t('bimcde', 'Reject')"
			size="normal"
			@closing="deciding = null">
			<p>
				<code>{{ deciding.review.containerCode }}</code> → {{ deciding.review.targetCode }}
			</p>
			<template v-if="deciding.mode === 'approve'">
				<h4>{{ t('bimcde', 'Automatic checks') }}</h4>
				<ul class="bimcde-reviews__checks" data-cy="auto-checks">
					<li v-for="c in deciding.review.checklistResult?.automatic ?? []" :key="c.key">
						<span aria-hidden="true">{{ c.ok ? '✓' : '✗' }}</span>
						<span class="hidden-visually">{{ c.ok ? t('bimcde', 'Passed') : t('bimcde', 'Failed') }}</span>
						{{ autoCheckLabel(c) }}
					</li>
				</ul>
				<NcNoteCard
					v-for="b in deciding.review.blockers"
					:key="b"
					type="error"
					data-cy="review-blocker"
					:text="b" />
				<template v-if="activeItems.length > 0">
					<h4>{{ t('bimcde', 'Review criteria') }}</h4>
					<template v-for="cat in categories" :key="cat.key">
						<fieldset v-if="itemsOf(cat.key).length > 0" class="bimcde-reviews__group">
							<legend>{{ cat.label }}</legend>
							<NcCheckboxRadioSwitch
								v-for="it in itemsOf(cat.key)"
								:key="it.key"
								:modelValue="checked.includes(it.key)"
								:data-cy="`criterion-${it.key}`"
								@update:modelValue="toggle(it.key, $event)">
								{{ it.label }}<template v-if="it.required">
									({{ t('bimcde', 'required') }})
								</template>
							</NcCheckboxRadioSwitch>
						</fieldset>
					</template>
				</template>
				<NcTextField v-model="comment" :label="t('bimcde', 'Comment (optional)')" />
			</template>
			<template v-else>
				<NcTextField v-model="comment" :label="t('bimcde', 'Reason (required)')" data-cy="reject-reason" />
				<label class="bimcde-field">
					<span>{{ t('bimcde', 'Requested changes (one per line, optional)') }}</span>
					<textarea v-model="changes" rows="4" data-cy="reject-changes" />
				</label>
			</template>
			<template #actions>
				<NcButton @click="deciding = null">
					{{ t('bimcde', 'Close') }}
				</NcButton>
				<NcButton
					variant="primary"
					:disabled="busy || (deciding.mode === 'reject' && comment.trim() === '') || (deciding.mode === 'approve' && !canConfirmApproval)"
					data-cy="review-confirm"
					@click="confirm">
					{{ deciding.mode === 'approve' ? t('bimcde', 'Approve') : t('bimcde', 'Reject') }}
				</NcButton>
			</template>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Revisões": fila de pedidos de revisão das equipes do usuário (o administrador vê os metadados de
 * todos), decisão do líder da equipe (aprovar com comentário, rejeitar com motivo e alterações) e a lista
 * de contêineres com o código de revisão no idioma de quem lê.
 */
import type { ChecklistConfig, ChecklistItem, ContainerItem, Review } from '../services/reviews.ts'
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
import ChecklistSettings from './ChecklistSettings.vue'
import { downloadFile } from '../services/api.ts'
import { autoCheckLabel, parseChanges, reviewsApi, reviewStatusLabel } from '../services/reviews.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const items = ref<Review[]>([])
const containers = ref<ContainerItem[]>([])
const selfApproval = ref(false)
const loading = ref(true)
const error = ref('')
const busy = ref(false)
const deciding = ref<{ mode: 'approve' | 'reject', review: Review } | null>(null)
const comment = ref('')
const changes = ref('')
const checklist = ref<ChecklistConfig | null>(null)
const checked = ref<string[]>([])
let timer: ReturnType<typeof setInterval> | undefined

/** Só líderes de equipe veem o botão de devolver ao WIP; o servidor confere a equipe de novo. */
const isLeader = computed(() => props.project.roles.includes('team_lead'))

/** Critérios em uso e a lista de categorias do checklist. */
const activeItems = computed<ChecklistItem[]>(() => checklist.value?.items.filter((i) => i.enabled) ?? [])
const categories = computed(() => checklist.value?.categories ?? [])

/** Os critérios obrigatórios estão marcados e nada bloqueia a aprovação? (o servidor confere de novo) */
const canConfirmApproval = computed(() => {
	const r = deciding.value?.review
	return r !== undefined && r.blockers.length === 0 && activeItems.value.every((i) => !i.required || checked.value.includes(i.key))
})

/**
 * Critérios em uso de uma categoria.
 *
 * @param key categoria
 */
function itemsOf(key: string): ChecklistItem[] {
	return activeItems.value.filter((i) => i.category === key)
}

/**
 * Marca ou desmarca um critério.
 *
 * @param key critério
 * @param on marcado?
 */
function toggle(key: string, on: boolean): void {
	checked.value = on ? [...new Set([...checked.value, key])] : checked.value.filter((k) => k !== key)
}

/** Lê o checklist da obra (a falha não impede o resto da aba). */
async function loadChecklist(): Promise<void> {
	try {
		checklist.value = await reviewsApi.checklist(props.project.id)
	} catch {
		checklist.value = null
	}
}

/** Lê pedidos e contêineres. */
async function load(): Promise<void> {
	try {
		const [r, c] = await Promise.all([reviewsApi.list(props.project.id), reviewsApi.containers(props.project.id)])
		items.value = r.items
		selfApproval.value = r.allow_self_approval
		containers.value = c.items
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 * Abre o diálogo de aprovação.
 *
 * @param r pedido
 */
function startApprove(r: Review): void {
	comment.value = ''
	checked.value = []
	deciding.value = { mode: 'approve', review: r }
}

/**
 * Abre o diálogo de rejeição.
 *
 * @param r pedido
 */
function startReject(r: Review): void {
	comment.value = ''
	changes.value = ''
	deciding.value = { mode: 'reject', review: r }
}

/** Confirma a decisão aberta. */
async function confirm(): Promise<void> {
	if (!deciding.value) {
		return
	}
	busy.value = true
	try {
		const { mode, review } = deciding.value
		if (mode === 'approve') {
			await reviewsApi.approve(props.project.id, review.id, comment.value, checked.value)
			showSuccess(t('bimcde', 'Approved'))
		} else {
			await reviewsApi.reject(props.project.id, review.id, comment.value, parseChanges(changes.value))
			showSuccess(t('bimcde', 'Rejected'))
		}
		deciding.value = null
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
		deciding.value = null
		await load()
	} finally {
		busy.value = false
	}
}

/**
 * Baixa o arquivo congelado (a rota exige o token CSRF: não dá para usar um link direto).
 *
 * @param r pedido
 */
async function download(r: Review): Promise<void> {
	try {
		await downloadFile(reviewsApi.contentUrl(props.project.id, r.id), r.containerCode)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 * Cancela o pedido.
 *
 * @param r pedido
 */
async function cancel(r: Review): Promise<void> {
	try {
		await reviewsApi.cancel(props.project.id, r.id)
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 * Devolve o contêiner compartilhado ao trabalho em andamento.
 *
 * @param c contêiner
 */
async function withdraw(c: ContainerItem): Promise<void> {
	try {
		await reviewsApi.withdraw(props.project.id, c.id)
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 * Liga ou desliga a autoaprovação (administrador).
 *
 * @param v novo valor
 */
async function setSelfApproval(v: boolean): Promise<void> {
	try {
		const out = await reviewsApi.setSelfApproval(props.project.id, v)
		selfApproval.value = out.allow_self_approval
		await load()
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

onMounted(() => {
	load()
	loadChecklist()
	// arquivos grandes são tratados em segundo plano: acompanha enquanto houver algo processando
	timer = setInterval(() => {
		if (items.value.some((r) => r.processing)) {
			load()
		}
	}, 5000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<style scoped>
.bimcde-reviews__checks {
	list-style: none;
	padding: 0;
}
.bimcde-reviews__group {
	border: 0;
	padding: 0;
	margin-block: calc(2 * var(--default-grid-baseline));
}
.bimcde-reviews__settings {
	margin-block: calc(2 * var(--default-grid-baseline));
}
</style>
