<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="!perms" :name="t('bimcde', 'Loading permissions')" />
		<template v-else-if="perms.mode === 'iso'">
			<h3>{{ t('bimcde', 'Permissions by role and area') }}</h3>
			<p class="bimcde-muted">
				{{ t('bimcde', 'Calculated from the shares of the project. Only the app changes them.') }}
			</p>
			<p v-if="canEdit" class="bimcde-muted" data-cy="matrix-edit-hint">
				{{ t('bimcde', 'As project administrator, you can change the cells with a list. Changes outside Management and Reference bypass the ISO 19650 workflow and ask for an express confirmation.') }}
			</p>
			<div
				class="bimcde-scroll"
				tabindex="0"
				role="region"
				:aria-label="t('bimcde', 'Permissions by role and area')">
				<table class="bimcde-table bimcde-matrix">
					<thead>
						<tr>
							<th scope="col">
								{{ t('bimcde', 'Role') }}
							</th>
							<th v-for="c in perms.columns" :key="c.key" scope="col">
								{{ areaLabel(c.key) }}
								<br><span class="bimcde-muted bimcde-path">{{ c.path }}</span>
							</th>
						</tr>
					</thead>
					<tbody>
						<tr v-for="r in perms.rows" :key="r.role">
							<th scope="row">
								{{ roleLabel(r.role) }}
							</th>
							<td v-for="(cell, i) in r.cells" :key="i" :class="cellClass(cell)">
								<select
									v-if="canEdit && (r.options?.[i]?.length ?? 0) > 1"
									class="bimcde-matrix__select"
									:value="r.levels?.[i] ?? ''"
									:disabled="savingCell"
									:aria-label="t('bimcde', 'Permission of {role} in {area}', { role: roleLabel(r.role), area: areaLabel(perms.columns[i]!.key) })"
									:data-cy="`cell-${r.role}-${perms.columns[i]!.key}`"
									@change="pickLevel(r, i, $event)">
									<option v-for="o in r.options![i]" :key="o" :value="o">
										{{ levelLabel(o) }}
									</option>
								</select>
								<template v-else>
									{{ permissionText(cell) }}
								</template>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</template>
		<template v-else>
			<h3>{{ t('bimcde', 'Storage mask rules') }}</h3>
			<NcNoteCard :type="perms.mask ? 'success' : 'warning'">
				<p v-if="perms.mask">
					{{ t('bimcde', 'The storage mask is enabled: inside the shared folder, only these rules allow writing. Without a matching rule, a path is read-only.') }}
				</p>
				<p v-else>
					{{ t('bimcde', 'The storage mask is disabled: the existing shares apply and everyone they reach can write. A server administrator enables it with occ (see the administrator guide).') }}
				</p>
			</NcNoteCard>
			<table class="bimcde-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Folder') }}</th>
						<th>{{ t('bimcde', 'Who') }}</th>
						<th>{{ t('bimcde', 'Permissions') }}</th>
						<th v-if="isAdmin">
							<span class="hidden-visually">{{ t('bimcde', 'Actions') }}</span>
						</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="r in perms.rules" :key="r.subject + '|' + r.path">
						<td>{{ r.path === '' ? '/' : r.path }}</td>
						<td>{{ subjectText(r.subject) }}</td>
						<td>{{ letterText(r.permissions) }}</td>
						<td v-if="isAdmin">
							<NcButton
								variant="tertiary"
								:aria-label="t('bimcde', 'Remove the rule of {who} on {path}', { who: subjectText(r.subject), path: r.path || '/' })"
								@click="removeRule(r)">
								{{ t('bimcde', 'Remove') }}
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
			<p class="bimcde-muted">
				{{ t('bimcde', 'Protected folders (cannot be renamed or deleted): {list}', { list: ['/', ...perms.structural].join(', ') }) }}
			</p>
			<template v-if="isAdmin && project.status === 'active'">
				<h3>{{ t('bimcde', 'New rule') }}</h3>
				<form class="bimcde-form" @submit.prevent="saveRule">
					<NcSelect
						v-model="ruleSubject"
						:options="subjectOptions"
						label="label"
						:inputLabel="t('bimcde', 'Who')"
						:clearable="false" />
					<NcTextField v-model="rulePath" :label="t('bimcde', 'Folder (relative to the project folder)')" />
					<fieldset class="bimcde-perms">
						<legend>{{ t('bimcde', 'Besides reading') }}</legend>
						<NcCheckboxRadioSwitch v-model="ruleBits" value="w">
							{{ t('bimcde', 'change') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch v-model="ruleBits" value="c">
							{{ t('bimcde', 'create') }}
						</NcCheckboxRadioSwitch>
						<NcCheckboxRadioSwitch v-model="ruleBits" value="d">
							{{ t('bimcde', 'delete') }}
						</NcCheckboxRadioSwitch>
					</fieldset>
					<div class="bimcde-form__actions">
						<NcButton type="submit" variant="primary" :disabled="!ruleSubject || savingRule">
							{{ t('bimcde', 'Save rule') }}
						</NcButton>
					</div>
				</form>
			</template>
		</template>

		<AccessSimulator :project="project" :isAdmin="isAdmin" />

		<NcDialog
			v-if="pending"
			:name="t('bimcde', 'Change a protected area?')"
			size="normal"
			@closing="cancelPending">
			<NcNoteCard type="warning" data-cy="sensitive-warning">
				<p>
					{{ t('bimcde', 'You are about to set {role} to "{level}" in {area}.', { role: roleLabel(pending.role), level: levelLabel(pending.level), area: areaLabel(pending.area) }) }}
				</p>
				<p v-if="pending.area === 'wip_other'">
					{{ t('bimcde', 'The work in progress of a team is private to it in ISO 19650. With this change, this role sees (or changes) the work in progress of every team.') }}
				</p>
				<p v-else>
					{{ t('bimcde', 'In ISO 19650, files reach this area only through the review workflow, with checksum and audit. With write access, this role can change or delete them directly, and the integrity check will report these changes.') }}
				</p>
				<p>{{ t('bimcde', 'The change is recorded in the audit trail with your name.') }}</p>
			</NcNoteCard>
			<NcCheckboxRadioSwitch v-model="pendingConfirmed" data-cy="sensitive-confirm-check">
				{{ t('bimcde', 'I understand the risks and want to make this change') }}
			</NcCheckboxRadioSwitch>
			<template #actions>
				<NcButton @click="cancelPending">
					{{ t('bimcde', 'Cancel') }}
				</NcButton>
				<NcButton
					variant="error"
					:disabled="!pendingConfirmed || savingCell"
					data-cy="sensitive-confirm"
					@click="confirmPending">
					{{ t('bimcde', 'Change permission') }}
				</NcButton>
			</template>
		</NcDialog>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Permissões": matriz papel × área (obra ISO, calculada pelo servidor a partir dos shares; o
 * administrador da obra muda as células editáveis, ADR-011) ou regras da máscara (obra legada; o
 * administrador edita). Abaixo, o simulador de acesso.
 *
 * Células de áreas sensíveis (Compartilhado, Publicado, Arquivado, WIP das outras equipes) só mudam
 * depois de um diálogo de alerta com confirmação expressa; o servidor também exige a confirmação.
 */
import type { AreaLevel, MatrixRow, Permissions, Project, Role, Rule } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcDialog from '@nextcloud/vue/components/NcDialog'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AccessSimulator from '../components/AccessSimulator.vue'
import { api } from '../services/api.ts'
import { areaLabel, letterText, PERM, permissionText, roleLabel, subjectText } from '../services/labels.ts'
import { ROLES } from '../types.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const perms = ref<Permissions | null>(null)
const error = ref('')
const ruleSubject = ref<{ id: string, label: string } | null>(null)
const rulePath = ref('')
const ruleBits = ref<string[]>(['w', 'c', 'd'])
const savingRule = ref(false)
const savingCell = ref(false)
const pending = ref<{ role: Role, area: string, level: AreaLevel } | null>(null)
const pendingConfirmed = ref(false)
/** Select que abriu o diálogo, para voltar ao valor anterior se o administrador cancelar. */
let pendingSelect: HTMLSelectElement | null = null

const canEdit = computed(() => props.isAdmin && props.project.status === 'active' && perms.value?.mode === 'iso')

const subjectOptions = computed(() => [
	...props.project.teams.map((x) => ({ id: 'team:' + x.code, label: subjectText('team:' + x.code) })),
	...ROLES.map((r) => ({ id: 'role:' + r, label: roleLabel(r) })),
])

/**
 * Classe da célula da matriz (sem acesso, leitura, escrita).
 *
 * @param cell bits de permissão
 */
function cellClass(cell: number | null): string {
	if (cell === null || !(cell & PERM.READ)) {
		return 'bimcde-matrix--none'
	}
	return cell & (PERM.UPDATE | PERM.CREATE | PERM.DELETE) ? 'bimcde-matrix--write' : 'bimcde-matrix--read'
}

/**
 * Rótulo de um nível de permissão.
 *
 * @param level nível
 */
function levelLabel(level: AreaLevel): string {
	switch (level) {
		case 'write':
			return t('bimcde', 'read and write')
		case 'read':
			return t('bimcde', 'read')
		default:
			return t('bimcde', 'no access')
	}
}

/**
 * O administrador escolheu um nível numa célula: áreas sensíveis passam pelo diálogo.
 *
 * @param r linha (papel)
 * @param i índice da coluna
 * @param ev evento change do select
 */
function pickLevel(r: MatrixRow, i: number, ev: Event): void {
	const select = ev.target as HTMLSelectElement
	const area = perms.value!.columns[i]!.key
	const level = select.value as AreaLevel
	if ((perms.value!.sensitive ?? []).includes(area)) {
		pending.value = { role: r.role, area, level }
		pendingConfirmed.value = false
		pendingSelect = select
		return
	}
	saveLevel(r.role, area, level, false, select)
}

/** Fecha o diálogo sem mudar nada. */
function cancelPending(): void {
	if (pendingSelect && perms.value) {
		// volta o select ao nível gravado
		pendingSelect.value = currentLevel(pending.value) ?? pendingSelect.value
	}
	pending.value = null
	pendingSelect = null
}

/**
 * Nível gravado de uma célula pendente.
 *
 * @param p célula
 */
function currentLevel(p: { role: Role, area: string } | null): string | null {
	if (!p || !perms.value) {
		return null
	}
	const col = perms.value.columns.findIndex((c) => c.key === p.area)
	return perms.value.rows.find((x) => x.role === p.role)?.levels?.[col] ?? null
}

/** Grava a célula confirmada no diálogo. */
async function confirmPending(): Promise<void> {
	if (!pending.value || !pendingConfirmed.value) {
		return
	}
	const p = pending.value
	const select = pendingSelect
	pending.value = null
	pendingSelect = null
	await saveLevel(p.role, p.area, p.level, true, select)
}

/**
 * Grava um nível.
 *
 * @param role papel
 * @param area área (chave da coluna)
 * @param level nível
 * @param confirmed confirmação expressa dada no diálogo
 * @param select select a restaurar em caso de erro
 */
async function saveLevel(role: Role, area: string, level: AreaLevel, confirmed: boolean, select: HTMLSelectElement | null): Promise<void> {
	savingCell.value = true
	error.value = ''
	try {
		perms.value = await api.setAreaPermission(props.project.id, { role, area, level, confirmed })
		showSuccess(t('bimcde', 'Permission changed.'))
	} catch (e: unknown) {
		error.value = (e as Error).message
		if (select) {
			select.value = currentLevel({ role, area }) ?? select.value
		}
	} finally {
		savingCell.value = false
	}
}

/** Lê a matriz ou as regras. */
async function load(): Promise<void> {
	error.value = ''
	try {
		perms.value = await api.permissions(props.project.id)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/** Grava a regra do formulário. */
async function saveRule(): Promise<void> {
	if (!ruleSubject.value) {
		return
	}
	savingRule.value = true
	error.value = ''
	try {
		perms.value = await api.setRule(props.project.id, {
			subject: ruleSubject.value.id,
			path: rulePath.value.trim(),
			permissions: 'r' + ruleBits.value.join(''),
		})
		showSuccess(t('bimcde', 'Rule saved.'))
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		savingRule.value = false
	}
}

/**
 * Remove uma regra.
 *
 * @param r regra
 */
async function removeRule(r: Rule): Promise<void> {
	error.value = ''
	try {
		perms.value = await api.removeRule(props.project.id, { subject: r.subject, path: r.path })
		showSuccess(t('bimcde', 'Rule removed.'))
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

watch(() => props.project.id, load, { immediate: true })
</script>

<style scoped lang="scss">
.bimcde-scroll {
	overflow-x: auto;
}

.bimcde-path {
	font-size: 0.85em;
}

.bimcde-matrix {
	td {
		white-space: nowrap;
	}

	&--none {
		color: var(--color-text-maxcontrast);
	}

	&--write {
		font-weight: bold;
	}

	&__select {
		min-width: 10em;
		font-weight: normal;
	}
}

.bimcde-perms {
	display: flex;
	flex-wrap: wrap;
	gap: var(--default-grid-baseline);
	border: none;
	padding: 0;

	legend {
		color: var(--color-text-maxcontrast);
	}
}
</style>
