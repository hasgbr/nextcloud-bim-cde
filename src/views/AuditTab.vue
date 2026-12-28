<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Audit trail') }}</h3>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcNoteCard v-if="integrityError" type="error" :text="integrityError" />
		<div class="bimcde-form">
			<p class="bimcde-muted">
				{{ n('bimcde', '%n entry', '%n entries', total) }}
			</p>
			<div class="bimcde-form__actions">
				<NcButton :disabled="exporting || total === 0" @click="exportCsv">
					{{ t('bimcde', 'Export CSV') }}
				</NcButton>
				<NcButton data-cy="audit-verify" :disabled="verifying" @click="verify">
					{{ t('bimcde', 'Verify integrity') }}
				</NcButton>
				<NcButton data-cy="audit-export-signed" :disabled="exporting || total === 0" @click="exportSigned">
					{{ t('bimcde', 'Export signed trail') }}
				</NcButton>
			</div>
		</div>
		<NcNoteCard v-if="verification && verification.ok" type="success" data-cy="audit-verify-ok">
			{{ n('bimcde', 'Integrity verified: %n record, chain intact.', 'Integrity verified: %n records, chain intact.', verification.entries) }}
		</NcNoteCard>
		<NcNoteCard v-else-if="verification" type="error" data-cy="audit-verify-fail">
			<p>{{ t('bimcde', 'The audit trail fails the integrity check.') }}</p>
			<ul>
				<li v-for="p in verification.problems" :key="`${p.seq}-${p.code}`">
					{{ p.message }}
				</li>
			</ul>
			<p v-if="verification.strays > 0">
				{{ n('bimcde', '%n record is outside its chain.', '%n records are outside their chain.', verification.strays) }}
			</p>
			<p v-if="verification.unsealed > 0">
				{{ n('bimcde', '%n record has no seal.', '%n records have no seal.', verification.unsealed) }}
			</p>
		</NcNoteCard>
		<h4>{{ t('bimcde', 'File integrity') }}</h4>
		<p v-if="integrity && !integrity.checked" class="bimcde-muted" data-cy="integrity-never">
			{{ t('bimcde', 'The files have not been checked yet. The check runs daily; an administrator can run it now with the occ command.') }}
		</p>
		<NcNoteCard v-else-if="integrity && integrity.ok" type="success" data-cy="integrity-ok">
			{{ t('bimcde', 'Last check: {date}. {files} files match the recorded checksums and sizes.', { date: dateTime(integrity.at), files: integrity.files }) }}
		</NcNoteCard>
		<NcNoteCard v-else-if="integrity" type="error" data-cy="integrity-fail">
			<p>{{ n('bimcde', 'Last check: {date}. %n problem found.', 'Last check: {date}. %n problems found.', integrity.problemCount, { date: dateTime(integrity.at) }) }}</p>
			<ul>
				<li v-for="(p, i) in integrity.problems" :key="i">
					{{ p.message }}
				</li>
			</ul>
		</NcNoteCard>
		<p v-if="integrity && integrity.checked && integrity.incomplete" class="bimcde-muted" data-cy="integrity-incomplete">
			{{ t('bimcde', 'The search for unregistered files stopped at its limit in this project; the teams checked rotate every day.') }}
		</p>
		<div class="bimcde-table-scroll" tabindex="0">
			<table class="bimcde-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'When') }}</th>
						<th>{{ t('bimcde', 'Who') }}</th>
						<th>{{ t('bimcde', 'What') }}</th>
						<th>{{ t('bimcde', 'Details') }}</th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="e in entries" :key="e.id">
						<td>{{ dateTime(e.createdAt) }}</td>
						<td>{{ e.actor ?? '' }}</td>
						<td>{{ actionLabel(e.action) }}</td>
						<td class="bimcde-details">
							{{ details(e) }}
						</td>
					</tr>
				</tbody>
			</table>
		</div>
		<nav v-if="pages > 1" class="bimcde-pager" :aria-label="t('bimcde', 'Pages')">
			<NcButton :disabled="page === 0" @click="go(page - 1)">
				{{ t('bimcde', 'Newer') }}
			</NcButton>
			<span>{{ t('bimcde', 'Page {page} of {pages}', { page: page + 1, pages }) }}</span>
			<NcButton :disabled="page >= pages - 1" @click="go(page + 1)">
				{{ t('bimcde', 'Older') }}
			</NcButton>
		</nav>
	</section>
</template>

<script setup lang="ts">
import type { AuditVerification } from '../services/audit.ts'
import type { IntegrityResult } from '../services/audit.ts'
/**
 * Aba "Auditoria" (só administrador da obra): trilha paginada, da mais recente para a mais
 * antiga, e exportação CSV gerada no navegador a partir da mesma API.
 */
import type { AuditEntry, Project } from '../types.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api, downloadFile } from '../services/api.ts'
import { auditExportUrl, getIntegrity, verifyAudit } from '../services/audit.ts'
import { auditCsv } from '../services/csv.ts'
import { actionLabel, dateTime } from '../services/labels.ts'

defineOptions({ inheritAttrs: false })
const props = defineProps<{ project: Project }>()

const PAGE = 50
const entries = ref<AuditEntry[]>([])
const total = ref(0)
const page = ref(0)
const error = ref('')
const exporting = ref(false)
const verifying = ref(false)
const verification = ref<AuditVerification | null>(null)
const integrity = ref<IntegrityResult | null>(null)
const integrityError = ref('')

const pages = computed(() => Math.max(1, Math.ceil(total.value / PAGE)))

/**
 * Dados do registro em texto curto.
 *
 * @param e registro
 */
function details(e: AuditEntry): string {
	const parts = Object.entries(e.data ?? {}).map(([k, v]) => `${k}: ${typeof v === 'string' ? v : JSON.stringify(v)}`)
	return parts.join('; ')
}

/**
 * Carrega uma página.
 *
 * @param p número da página (0 = mais recente)
 */
async function go(p: number): Promise<void> {
	error.value = ''
	try {
		const res = await api.audit(props.project.id, PAGE, p * PAGE)
		entries.value = res.entries
		total.value = res.total
		page.value = p
	} catch (e: unknown) {
		error.value = (e as Error).message
	}
}

/** Confere a cadeia de selos e mostra o resultado. */
async function verify(): Promise<void> {
	verifying.value = true
	error.value = ''
	try {
		verification.value = await verifyAudit(props.project.id)
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		verifying.value = false
	}
}

/** Baixa a trilha assinada (JSON verificável com `occ bimcde:audit:verify --file`). */
async function exportSigned(): Promise<void> {
	exporting.value = true
	error.value = ''
	try {
		await downloadFile(auditExportUrl(props.project.id), `${props.project.code}-audit-trail.json`)
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		exporting.value = false
	}
}

/** Baixa toda a trilha em CSV (páginas de 200). */
async function exportCsv(): Promise<void> {
	exporting.value = true
	error.value = ''
	try {
		const all: AuditEntry[] = []
		for (let offset = 0; ; offset += 200) {
			const res = await api.audit(props.project.id, 200, offset)
			all.push(...res.entries)
			if (res.entries.length < 200 || all.length >= res.total) {
				break
			}
		}
		const blob = new Blob([auditCsv(all)], { type: 'text/csv;charset=utf-8' })
		const a = document.createElement('a')
		a.href = URL.createObjectURL(blob)
		a.download = `${props.project.code}-audit.csv`
		a.click()
		URL.revokeObjectURL(a.href)
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		exporting.value = false
	}
}

/** Carrega o resultado da última verificação de integridade dos arquivos. */
async function loadIntegrity(): Promise<void> {
	try {
		integrity.value = await getIntegrity(props.project.id)
	} catch (e: unknown) {
		integrityError.value = (e as Error).message
	}
}

watch(() => props.project.id, () => {
	void loadIntegrity()
	return go(0)
}, { immediate: true })
</script>

<style scoped lang="scss">
.bimcde-details {
	word-break: break-word;
	font-size: 0.9em;
}

.bimcde-pager {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block-start: calc(var(--default-grid-baseline) * 3);
}
</style>
