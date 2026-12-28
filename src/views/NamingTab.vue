<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'File name convention') }}</h3>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="!draft" :name="t('bimcde', 'Loading')" />
		<template v-else>
			<p class="bimcde-muted">
				{{ t('bimcde', 'Every container has a unique name made of fields separated by a delimiter. Each field uses a list of agreed codes or a rule of characters and length. The name is checked when a file is sent for review.') }}
			</p>
			<p v-if="!custom" class="bimcde-muted" data-cy="naming-default">
				{{ t('bimcde', 'This project uses the default convention.') }}
			</p>
			<p>
				<strong>{{ t('bimcde', 'Example:') }}</strong>
				<code data-cy="naming-example">{{ example }}</code>
			</p>

			<form class="bimcde-form" @submit.prevent="save">
				<label v-if="isAdmin" class="bimcde-field bimcde-field--compact">
					<span>{{ t('bimcde', 'Delimiter') }}</span>
					<select v-model="draft.delimiter" data-cy="naming-delimiter">
						<option value="-">
							-
						</option>
						<option value="_">
							_
						</option>
					</select>
				</label>
				<div class="bimcde-table-scroll" tabindex="0">
					<table class="bimcde-table" data-cy="naming-fields">
						<thead>
							<tr>
								<th>{{ t('bimcde', 'Field') }}</th>
								<th>{{ t('bimcde', 'Label (pt_BR)') }}</th>
								<th>{{ t('bimcde', 'Label (English)') }}</th>
								<th>{{ t('bimcde', 'Required') }}</th>
								<th>{{ t('bimcde', 'Rule') }}</th>
								<th v-if="isAdmin" />
							</tr>
						</thead>
						<tbody>
							<tr v-for="(f, i) in draft.fields" :key="i" data-cy="naming-field">
								<td>
									<NcTextField v-if="isAdmin" v-model="f.key" :label="t('bimcde', 'Key')" />
									<code v-else>{{ f.key }}</code>
								</td>
								<td>
									<NcTextField v-if="isAdmin" v-model="f.label_pt" :label="t('bimcde', 'Label (pt_BR)')" />
									<template v-else>
										{{ f.label_pt }}
									</template>
								</td>
								<td>
									<NcTextField v-if="isAdmin" v-model="f.label_en" :label="t('bimcde', 'Label (English)')" />
									<template v-else>
										{{ f.label_en }}
									</template>
								</td>
								<td>
									<NcCheckboxRadioSwitch v-if="isAdmin" v-model="f.required">
										{{ t('bimcde', 'Required') }}
									</NcCheckboxRadioSwitch>
									<template v-else>
										{{ f.required ? t('bimcde', 'Yes') : t('bimcde', 'No') }}
									</template>
								</td>
								<td>
									<template v-if="isAdmin">
										<label class="bimcde-field">
											<span>{{ t('bimcde', 'Accepted codes (one per line; empty = use the character rule)') }}</span>
											<textarea
												:value="f.codes.join('\n')"
												rows="3"
												data-cy="naming-codes"
												@input="f.codes = parseCodes(($event.target as HTMLTextAreaElement).value)" />
										</label>
										<div v-if="f.codes.length === 0" class="bimcde-inline">
											<label class="bimcde-field">
												<span>{{ t('bimcde', 'Characters') }}</span>
												<select v-model="f.charset">
													<option value="digits">
														{{ t('bimcde', 'digits only') }}
													</option>
													<option value="letters">
														{{ t('bimcde', 'letters only') }}
													</option>
													<option value="upper_alnum">
														{{ t('bimcde', 'uppercase letters and digits') }}
													</option>
													<option value="alnum">
														{{ t('bimcde', 'letters and digits') }}
													</option>
												</select>
											</label>
											<NcTextField v-model.number="f.min" type="number" :label="t('bimcde', 'Minimum length')" />
											<NcTextField v-model.number="f.max" type="number" :label="t('bimcde', 'Maximum length')" />
										</div>
									</template>
									<template v-else>
										{{ ruleText(f) }}
									</template>
								</td>
								<td v-if="isAdmin" class="bimcde-actions">
									<NcButton :disabled="i === 0" :aria-label="t('bimcde', 'Move up')" @click="move(i, -1)">
										↑
									</NcButton>
									<NcButton :disabled="i === draft.fields.length - 1" :aria-label="t('bimcde', 'Move down')" @click="move(i, 1)">
										↓
									</NcButton>
									<NcButton :aria-label="t('bimcde', 'Remove field')" @click="remove(i)">
										{{ t('bimcde', 'Remove') }}
									</NcButton>
								</td>
							</tr>
						</tbody>
					</table>
				</div>
				<div v-if="isAdmin" class="bimcde-form__actions">
					<NcButton data-cy="naming-add" @click="add">
						{{ t('bimcde', 'Add field') }}
					</NcButton>
					<NcButton
						type="submit"
						variant="primary"
						:disabled="saving"
						data-cy="naming-save">
						{{ t('bimcde', 'Save convention') }}
					</NcButton>
				</div>
			</form>

			<h3>{{ t('bimcde', 'Check a file name') }}</h3>
			<form class="bimcde-form" @submit.prevent="check">
				<NcTextField v-model="probe" :label="t('bimcde', 'File name')" data-cy="naming-probe" />
				<div class="bimcde-form__actions">
					<NcButton type="submit" :disabled="probe.trim() === ''" data-cy="naming-check">
						{{ t('bimcde', 'Check') }}
					</NcButton>
				</div>
			</form>
			<NcNoteCard
				v-if="result?.valid"
				type="success"
				:text="t('bimcde', 'The name follows the convention.')"
				data-cy="naming-ok" />
			<NcNoteCard v-else-if="result" type="warning" data-cy="naming-problems">
				<ul>
					<li v-for="(p, i) in result.errors" :key="i">
						{{ p.message }}
					</li>
				</ul>
			</NcNoteCard>

			<h3>{{ t('bimcde', 'Classification table') }}</h3>
			<p class="bimcde-muted">
				{{ t('bimcde', 'The project\'s own classification table (for example, the Brazilian construction classification), imported from a CSV file with the columns "code;description". Importing replaces the whole table.') }}
			</p>
			<p data-cy="class-count">
				{{ n('bimcde', '%n item in the table.', '%n items in the table.', total) }}
			</p>
			<template v-if="isAdmin">
				<label class="bimcde-field">
					<span>{{ t('bimcde', 'CSV file') }}</span>
					<input
						class="bimcde-file"
						type="file"
						accept=".csv,text/csv,text/plain"
						data-cy="class-file"
						@change="importFile">
				</label>
			</template>
			<form class="bimcde-form" @submit.prevent="search">
				<NcTextField v-model="query" :label="t('bimcde', 'Search by code or description')" data-cy="class-query" />
			</form>
			<ul v-if="items.length" class="bimcde-list" data-cy="class-items">
				<li v-for="it in items" :key="it.code">
					<code>{{ it.code }}</code> {{ it.description }}
				</li>
			</ul>
		</template>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Nomes de arquivo": convenção de nomenclatura da obra (todos leem; o administrador edita), teste de
 * um nome e tabela de classificação (importada de CSV pelo administrador, com busca para todos).
 */
import type { ClassificationItem, NamingConvention, NamingField, NamingResult } from '../services/naming.ts'
import type { Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, onMounted, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { blankField, exampleName, namingApi, parseCodes } from '../services/naming.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const draft = ref<NamingConvention | null>(null)
const custom = ref(false)
const error = ref('')
const saving = ref(false)
const probe = ref('')
const result = ref<NamingResult | null>(null)
const query = ref('')
const items = ref<ClassificationItem[]>([])
const total = ref(0)

const example = computed(() => (draft.value ? exampleName(draft.value) : ''))

/**
 * Regra de um campo em texto, para quem só lê.
 *
 * @param f
 */
function ruleText(f: NamingField): string {
	if (f.codes.length > 0) {
		return f.codes.join(', ')
	}
	const kind = {
		digits: t('bimcde', 'digits only'),
		letters: t('bimcde', 'letters only'),
		upper_alnum: t('bimcde', 'uppercase letters and digits'),
		alnum: t('bimcde', 'letters and digits'),
	}[f.charset]
	return `${kind}, ${f.min === f.max ? f.min : `${f.min}–${f.max}`}`
}

/**
 *
 */
async function load(): Promise<void> {
	error.value = ''
	try {
		const s = await namingApi.state(props.project.id)
		draft.value = s.convention
		custom.value = s.custom
		total.value = s.classification_count
		await search()
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 *
 */
function add(): void {
	draft.value?.fields.push(blankField(draft.value.fields.length + 1))
}

/**
 *
 * @param i
 */
function remove(i: number): void {
	draft.value?.fields.splice(i, 1)
}

/**
 *
 * @param i
 * @param by
 */
function move(i: number, by: -1 | 1): void {
	const fields = draft.value?.fields
	if (!fields) {
		return
	}
	const [f] = fields.splice(i, 1)
	fields.splice(i + by, 0, f!)
}

/**
 *
 */
async function save(): Promise<void> {
	if (!draft.value) {
		return
	}
	saving.value = true
	error.value = ''
	try {
		const saved = await namingApi.save(props.project.id, draft.value)
		draft.value = saved.convention
		custom.value = true
		result.value = null
		showSuccess(t('bimcde', 'Convention saved.'))
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		saving.value = false
	}
}

/**
 *
 */
async function check(): Promise<void> {
	error.value = ''
	try {
		result.value = await namingApi.validate(props.project.id, probe.value)
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 *
 */
async function search(): Promise<void> {
	try {
		const r = await namingApi.classifications(props.project.id, query.value)
		items.value = r.items
		total.value = r.total
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/**
 *
 * @param ev
 */
async function importFile(ev: Event): Promise<void> {
	const input = ev.target as HTMLInputElement
	const file = input.files?.[0]
	if (!file) {
		return
	}
	error.value = ''
	try {
		const r = await namingApi.importClassifications(props.project.id, await file.text())
		showSuccess(n('bimcde', '%n item imported.', '%n items imported.', r.imported))
		query.value = ''
		await search()
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		input.value = ''
	}
}

watch(query, () => {
	void search()
})
onMounted(load)
</script>

<style scoped lang="scss">
.bimcde-inline {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-start: calc(var(--default-grid-baseline) * 2);

	> * {
		flex: 1 1 180px;
		min-width: 0;
	}
}

[data-cy='naming-fields'] {
	td:nth-child(1) {
		min-width: 120px;
	}

	td:nth-child(2),
	td:nth-child(3) {
		min-width: 160px;
	}

	td:nth-child(5) {
		min-width: 280px;
	}
}

.bimcde-actions {
	white-space: nowrap;
}

.bimcde-list {
	margin-block-start: calc(var(--default-grid-baseline) * 2);
}
</style>
