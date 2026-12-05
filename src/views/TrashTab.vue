<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section>
		<h3>{{ t('bimcde', 'Project trash') }}</h3>
		<p class="bimcde-muted">
			{{ t('bimcde', 'Files and folders that members deleted from the work-in-progress folders. Restoring runs in the background and can take a few minutes; the notification bell tells you when it is done.') }}
		</p>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<NcNoteCard v-if="queued" type="success" :text="t('bimcde', 'Restore requested. The item returns to its folder in a few minutes.')" />
		<NcLoadingIcon v-if="loading" :name="t('bimcde', 'Loading the trash')" />
		<NcNoteCard v-else-if="page && !page.available" type="warning" :text="t('bimcde', 'The trash bin app is disabled, so deleted files cannot be recovered. Ask a server administrator to enable it.')" />
		<NcEmptyContent v-else-if="page && page.total === 0" :name="t('bimcde', 'The trash is empty')" />
		<template v-else-if="page">
			<table class="bimcde-table">
				<thead>
					<tr>
						<th>{{ t('bimcde', 'Name') }}</th>
						<th>{{ t('bimcde', 'Folder') }}</th>
						<th>{{ t('bimcde', 'Deleted') }}</th>
						<th>{{ t('bimcde', 'Deleted by') }}</th>
						<th><span class="hidden-visually">{{ t('bimcde', 'Actions') }}</span></th>
					</tr>
				</thead>
				<tbody>
					<tr v-for="i in page.items" :key="i.trashName + i.fileId">
						<td>{{ i.name }}<span v-if="i.isDir" class="bimcde-muted"> ({{ t('bimcde', 'folder') }})</span></td>
						<td class="bimcde-path">
							{{ parentPath(i.path) }}
						</td>
						<td>{{ dateTime(i.deletedAt) }}</td>
						<td>{{ i.deletedBy?.name ?? '' }}</td>
						<td>
							<NcButton
								variant="secondary"
								:disabled="busy === i.trashName"
								:aria-label="t('bimcde', 'Restore {name}', { name: i.name })"
								@click="restore(i)">
								{{ t('bimcde', 'Restore') }}
							</NcButton>
						</td>
					</tr>
				</tbody>
			</table>
			<nav v-if="pages > 1" class="bimcde-pager" :aria-label="t('bimcde', 'Pages')">
				<NcButton :disabled="pageNo === 0" @click="go(pageNo - 1)">
					{{ t('bimcde', 'Newer') }}
				</NcButton>
				<span>{{ t('bimcde', 'Page {page} of {pages}', { page: pageNo + 1, pages }) }}</span>
				<NcButton :disabled="pageNo >= pages - 1" @click="go(pageNo + 1)">
					{{ t('bimcde', 'Older') }}
				</NcButton>
			</nav>
		</template>
	</section>
</template>

<script setup lang="ts">
/**
 * Aba "Lixeira da obra" (administrador e líderes de equipe): itens que os membros excluíram do
 * WIP. A restauração é pedida aqui e feita pelo cron como conta de serviço; o servidor decide
 * quem pode restaurar o quê (a lista já vem filtrada pelo papel).
 */
import type { Project, TrashItem, TrashPage } from '../types.ts'

import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import { api } from '../services/api.ts'
import { dateTime } from '../services/labels.ts'

defineOptions({ inheritAttrs: false })
const props = defineProps<{ project: Project }>()

const PAGE = 25
const page = ref<TrashPage | null>(null)
const pageNo = ref(0)
const loading = ref(false)
const error = ref('')
const queued = ref(false)
const busy = ref('')

const pages = computed(() => Math.max(1, Math.ceil((page.value?.total ?? 0) / PAGE)))

/**
 * Pasta que continha o item (o caminho sem o nome).
 *
 * @param path caminho relativo à obra
 */
function parentPath(path: string): string {
	const i = path.lastIndexOf('/')
	return i < 0 ? '' : path.slice(0, i)
}

/**
 * Carrega uma página.
 *
 * @param n número da página (0 = mais recente)
 */
async function go(n: number): Promise<void> {
	error.value = ''
	loading.value = true
	try {
		page.value = await api.trash(props.project.id, PAGE, n * PAGE)
		pageNo.value = n
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		loading.value = false
	}
}

/**
 * Pede a restauração de um item.
 *
 * @param item item da lista
 */
async function restore(item: TrashItem): Promise<void> {
	error.value = ''
	queued.value = false
	busy.value = item.trashName
	try {
		await api.restoreTrash(props.project.id, { trashName: item.trashName, fileId: item.fileId })
		queued.value = true
	} catch (e: unknown) {
		error.value = (e as Error).message
	} finally {
		busy.value = ''
	}
}

watch(() => props.project.id, () => go(0), { immediate: true })
</script>

<style scoped lang="scss">
.bimcde-path {
	word-break: break-word;
	font-size: 0.9em;
}

.bimcde-pager {
	display: flex;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 3);
	margin-block-start: calc(var(--default-grid-baseline) * 3);
}
</style>
