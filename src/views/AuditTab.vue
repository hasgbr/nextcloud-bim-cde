<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Audit trail') }}</h3>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<div class="bimcde-form">
			<p class="bimcde-muted">
				{{ n('bimcde', '%n entry', '%n entries', total) }}
			</p>
			<div class="bimcde-form__actions">
				<NcButton :disabled="exporting || total === 0" @click="exportCsv">
					{{ t('bimcde', 'Export CSV') }}
				</NcButton>
			</div>
		</div>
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
/**
 * Aba "Auditoria" (só administrador da obra): trilha paginada, da mais recente para a mais
 * antiga, e exportação CSV gerada no navegador a partir da mesma API.
 */
import type { AuditEntry, Project } from '../types.ts'

import { n, t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../services/api.ts'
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

watch(() => props.project.id, () => go(0), { immediate: true })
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
