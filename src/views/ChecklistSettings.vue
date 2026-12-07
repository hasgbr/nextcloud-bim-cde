<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="bimcde-checklist" data-cy="checklist-settings">
		<h4>{{ t('bimcde', 'Review checklist') }}</h4>
		<p class="bimcde-muted">
			{{ t('bimcde', 'The criteria the team leader confirms when approving, grouped by the review categories. A required criterion has to be confirmed before a request can be approved.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcLoadingIcon v-if="!config" :name="t('bimcde', 'Loading')" />
		<template v-else>
			<fieldset>
				<legend>{{ t('bimcde', 'IFC schemas the project accepts (none ticked: any)') }}</legend>
				<NcCheckboxRadioSwitch
					v-for="s in config.knownSchemas"
					:key="s"
					:modelValue="schemas.includes(s)"
					:data-cy="`schema-${s}`"
					@update:modelValue="toggleSchema(s, $event)">
					{{ s }}
				</NcCheckboxRadioSwitch>
			</fieldset>

			<table class="bimcde-table" data-cy="checklist-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Category') }}</th>
						<th>{{ t('bimcde', 'Criterion') }}</th>
						<th>{{ t('bimcde', 'In use') }}</th>
						<th>{{ t('bimcde', 'Required') }}</th>
						<th />
					</tr>
				</thead>
				<tbody>
					<tr v-for="(it, i) in items" :key="it.key" data-cy="checklist-row">
						<td>{{ categoryLabel(it.category) }}</td>
						<td>{{ it.label }}</td>
						<td>
							<NcCheckboxRadioSwitch v-model="it.enabled" :aria-label="t('bimcde', 'In use')" />
						</td>
						<td>
							<NcCheckboxRadioSwitch v-model="it.required" :disabled="!it.enabled" :aria-label="t('bimcde', 'Required')" />
						</td>
						<td>
							<NcButton v-if="it.custom" @click="items.splice(i, 1)">
								{{ t('bimcde', 'Remove') }}
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>

			<div class="bimcde-checklist__add">
				<label class="bimcde-field">
					<span>{{ t('bimcde', 'Category') }}</span>
					<select v-model="newCategory" data-cy="checklist-new-category">
						<option v-for="c in config.categories" :key="c.key" :value="c.key">{{ c.label }}</option>
					</select>
				</label>
				<NcTextField v-model="newText" :label="t('bimcde', 'New criterion')" data-cy="checklist-new-text" />
				<NcButton :disabled="newText.trim() === ''" data-cy="checklist-add" @click="add">
					{{ t('bimcde', 'Add criterion') }}
				</NcButton>
			</div>
			<NcButton
				variant="primary"
				:disabled="busy"
				data-cy="checklist-save"
				@click="save">
				{{ t('bimcde', 'Save checklist') }}
			</NcButton>
		</template>
	</section>
</template>

<script setup lang="ts">
/**
 * Configuração do checklist de revisão da obra (administrador): esquemas IFC aceitos, critérios padrão
 * (ligar, desligar, tornar obrigatórios) e critérios próprios. O servidor confere tudo de novo.
 */
import type { ChecklistConfig, ChecklistItem } from '../services/reviews.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { onMounted, ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { reviewsApi } from '../services/reviews.ts'

const props = defineProps<{ projectId: number }>()
const emit = defineEmits<{ (e: 'saved'): void }>()

const config = ref<ChecklistConfig | null>(null)
const items = ref<ChecklistItem[]>([])
const schemas = ref<string[]>([])
const error = ref('')
const busy = ref(false)
const newCategory = ref('completeness')
const newText = ref('')

/**
 * Rótulo da categoria.
 *
 * @param key categoria
 */
function categoryLabel(key: string): string {
	return config.value?.categories.find((c) => c.key === key)?.label ?? key
}

/**
 * Copia a configuração do servidor para o formulário.
 *
 * @param c configuração
 */
function apply(c: ChecklistConfig): void {
	config.value = c
	items.value = c.items.map((it) => ({ ...it }))
	schemas.value = [...c.ifcSchemas]
}

/**
 * Marca ou desmarca um esquema aceito.
 *
 * @param s esquema
 * @param on marcado?
 */
function toggleSchema(s: string, on: boolean): void {
	schemas.value = on ? [...new Set([...schemas.value, s])] : schemas.value.filter((x) => x !== s)
}

/** Acrescenta um critério próprio ao formulário. */
function add(): void {
	const key = 'custom-' + Math.random().toString(36).slice(2, 8)
	items.value.push({ key, category: newCategory.value, categoryLabel: categoryLabel(newCategory.value), label: newText.value.trim(), required: false, enabled: true, custom: true, text: newText.value.trim() })
	newText.value = ''
}

/** Grava a configuração. */
async function save(): Promise<void> {
	busy.value = true
	try {
		apply(await reviewsApi.saveChecklist(props.projectId, {
			ifc_schemas: schemas.value,
			items: items.value.map((it) => ({ key: it.key, category: it.category, required: it.enabled && it.required, enabled: it.enabled, ...(it.custom ? { text: it.text ?? it.label } : {}) })),
		}))
		error.value = ''
		showSuccess(t('bimcde', 'Review checklist saved'))
		emit('saved')
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = false
	}
}

onMounted(async () => {
	try {
		apply(await reviewsApi.checklist(props.projectId))
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
})
</script>

<style scoped>
.bimcde-checklist__add {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	align-items: flex-end;
	margin-block: calc(2 * var(--default-grid-baseline));
}
</style>
