<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Metadata exchange') }}</h3>
		<p class="bimcde-muted">
			{{ t('bimcde', 'The document register lists every container you can see, with its state, revision, suitability, classification, checksum and path, in a spreadsheet that other CDEs and tools can read. State and revision codes use the language of the project documents.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<div class="bimcde-meta__bar">
			<NcButton data-cy="meta-export-csv" @click="download('csv')">
				{{ t('bimcde', 'Export CSV') }}
			</NcButton>
			<NcButton data-cy="meta-export-xlsx" @click="download('xlsx')">
				{{ t('bimcde', 'Export XLSX') }}
			</NcButton>
		</div>

		<template v-if="isAdmin && project.status === 'active'">
			<h4>{{ t('bimcde', 'Import metadata') }}</h4>
			<p class="bimcde-muted">
				{{ t('bimcde', 'Send a spreadsheet exported from the register after editing the title, description, suitability code or classification. Containers are matched by ID; a column that is not in the file is left as it is, and an empty cell clears the field. State, revision and file never change here. Nothing is saved until you confirm, and a single error stops the whole import.') }}
			</p>
			<input
				ref="fileInput"
				class="bimcde-file"
				type="file"
				accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
				:aria-label="t('bimcde', 'Spreadsheet file (CSV or XLSX)')"
				data-cy="meta-file"
				@change="onFile">
			<NcNoteCard v-if="report" :type="report.errors > 0 ? 'error' : report.applied ? 'success' : 'info'" data-cy="meta-report">
				<template v-if="report.applied">
					{{ t('bimcde', 'Import done: {changed} containers changed, {unchanged} unchanged.', { changed: report.changed, unchanged: report.unchanged }) }}
				</template>
				<template v-else>
					{{ t('bimcde', 'Simulation: {changed} to change, {unchanged} unchanged, {errors} with errors.', { changed: report.changed, unchanged: report.unchanged, errors: report.errors }) }}
				</template>
			</NcNoteCard>
			<table v-if="report && !report.applied" class="bimcde-table" data-cy="meta-report-rows">
				<tbody>
					<tr v-for="r in report.rows" :key="r.line" :data-action="r.action">
						<td>{{ t('bimcde', 'Line {line}', { line: r.line }) }}</td>
						<td><code>{{ r.containerId }}</code></td>
						<td>
							<template v-if="r.action === 'update'">
								<div v-for="c in r.changes" :key="c.field">
									<strong>{{ fieldLabel(c.field) }}:</strong> {{ c.from === '' ? '—' : c.from }} → {{ c.to === '' ? '—' : c.to }}
								</div>
							</template>
							<template v-else-if="r.action === 'unchanged'">
								{{ t('bimcde', 'No change') }}
							</template>
							<template v-else>
								{{ r.messages.join(' ') }}
							</template>
						</td>
					</tr>
				</tbody>
			</table>
			<NcButton
				v-if="report && !report.applied && report.errors === 0 && report.changed > 0"
				variant="primary"
				:disabled="busy"
				data-cy="meta-apply"
				@click="applyImport">
				{{ t('bimcde', 'Apply import') }}
			</NcButton>
		</template>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Metadados": exporta o registro de documentos (CSV/XLSX) e, para o administrador, importa metadados
 * editados fora do app com simulação antes de aplicar. O servidor decide quem pode o quê.
 */
import type { MetadataReport } from '../services/metadata.ts'
import type { Project } from '../types.ts'

import { showSuccess } from '@nextcloud/dialogs'
import { t } from '@nextcloud/l10n'
import { ref } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { downloadFile } from '../services/api.ts'
import { toBase64 } from '../services/deliverables.ts'
import { fieldLabel, metadataApi, metadataExportUrl } from '../services/metadata.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const busy = ref(false)
const error = ref('')
const report = ref<MetadataReport | null>(null)
const pending = ref<{ format: 'csv' | 'xlsx', content: string } | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)

/**
 * Baixa o registro pela sessão, com o token CSRF.
 *
 * @param format formato do arquivo
 */
async function download(format: 'csv' | 'xlsx'): Promise<void> {
	try {
		await downloadFile(metadataExportUrl(props.project.id, format), `registry.${format}`)
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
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
		report.value = await metadataApi.import(props.project.id, pending.value.format, pending.value.content, true)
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
		report.value = await metadataApi.import(props.project.id, pending.value.format, pending.value.content, false)
		pending.value = null
		if (fileInput.value) {
			fileInput.value.value = ''
		}
		showSuccess(t('bimcde', 'Metadata imported'))
		error.value = ''
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = false
	}
}
</script>

<style scoped>
.bimcde-meta__bar {
	display: flex;
	flex-wrap: wrap;
	gap: calc(2 * var(--default-grid-baseline));
	margin-block: calc(3 * var(--default-grid-baseline));
}
</style>
