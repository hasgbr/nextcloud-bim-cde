<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<section class="bimcde-simulator">
		<h3>{{ t('bimcde', 'Access simulator') }}</h3>
		<p class="bimcde-muted">
			{{ isAdmin
				? t('bimcde', 'See what a person can do on a path of the project, and why.')
				: t('bimcde', 'See what you can do on a path of the project, and why.') }}
		</p>
		<form class="bimcde-form" @submit.prevent="simulate">
			<NcSelect
				v-if="isAdmin"
				v-model="who"
				:options="memberOptions"
				label="label"
				:inputLabel="t('bimcde', 'Person')"
				:clearable="false" />
			<NcTextField v-model="path" :label="t('bimcde', 'Path (relative to the project folder)')" />
			<div class="bimcde-form__actions">
				<NcButton type="submit" :disabled="busy">
					{{ t('bimcde', 'Simulate') }}
				</NcButton>
			</div>
		</form>
		<NcNoteCard v-if="error" type="error" :text="error" />
		<dl v-if="result" class="bimcde-result" aria-live="polite">
			<dt>{{ t('bimcde', 'Effective permission') }}</dt>
			<dd data-test="effective">
				{{ result.effective === null ? t('bimcde', 'cannot see this path') : permissionText(result.effective) }}
			</dd>
			<template v-if="result.userPath">
				<dt>{{ t('bimcde', 'Where the person sees it') }}</dt>
				<dd>{{ result.userPath }}</dd>
			</template>
			<dt>{{ t('bimcde', 'Participations') }}</dt>
			<dd>{{ result.memberships.length ? result.memberships.map(membershipText).join(', ') : t('bimcde', 'none') }}</dd>
			<dt>{{ t('bimcde', 'Shares that cover the path') }}</dt>
			<dd>
				<ul v-if="result.shares.length">
					<li v-for="(s, i) in result.shares" :key="i">
						{{ s.source || '/' }}: {{ permissionText(s.permissions) }}
						<span class="bimcde-muted">
							({{ s.member ? t('bimcde', 'the person is in this share') : t('bimcde', 'the person is not in this share') }})
						</span>
					</li>
				</ul>
				<template v-else>
					{{ t('bimcde', 'none') }}
				</template>
			</dd>
			<template v-if="project.mode === 'legacy'">
				<dt>{{ t('bimcde', 'Storage mask rule') }}</dt>
				<dd>
					{{ permissionText(result.layer2) }}
					<span class="bimcde-muted">({{ result.layer2Active ? t('bimcde', 'mask enabled') : t('bimcde', 'mask disabled') }})</span>
				</dd>
			</template>
			<template v-if="result.structural">
				<dt>{{ t('bimcde', 'Protected folder') }}</dt>
				<dd>{{ t('bimcde', 'cannot be renamed or deleted') }}</dd>
			</template>
		</dl>
	</section>
</template>

<script setup lang="ts">
/**
 * Simulador de acesso (rota `/access`): "o que esta pessoa pode fazer neste caminho, e por quê".
 * Quem não administra a obra só simula o próprio acesso.
 */
import type { Access, Member, Project } from '../types.ts'

import { getCurrentUser } from '@nextcloud/auth'
import { t } from '@nextcloud/l10n'
import { computed, ref, watch } from 'vue'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { api } from '../services/api.ts'
import { permissionText, roleLabel } from '../services/labels.ts'

const props = defineProps<{ project: Project, isAdmin: boolean }>()

const members = ref<Member[]>([])
const who = ref<{ id: string, label: string } | null>(null)
const path = ref('')
const result = ref<Access | null>(null)
const error = ref('')
const busy = ref(false)

const memberOptions = computed(() => {
	const me = getCurrentUser()
	const seen = new Set<string>()
	const out: { id: string, label: string }[] = []
	if (me) {
		out.push({ id: me.uid, label: t('bimcde', 'Me ({name})', { name: me.displayName ?? me.uid }) })
		seen.add(me.uid)
	}
	for (const m of members.value) {
		if (m.principalType === 'user' && !seen.has(m.principalId)) {
			seen.add(m.principalId)
			out.push({ id: m.principalId, label: m.displayName })
		}
	}
	return out
})

/**
 * Participação em texto (`team_member@ELE` → "Membro da equipe de tarefa (ELE)").
 *
 * @param m participação no formato do servidor
 */
function membershipText(m: string): string {
	const [role, team] = m.split('@')
	return team ? `${roleLabel(role)} (${team})` : roleLabel(role)
}

/** Pergunta ao servidor. */
async function simulate(): Promise<void> {
	busy.value = true
	error.value = ''
	try {
		result.value = await api.access(props.project.id, path.value.trim(), props.isAdmin ? who.value?.id : undefined)
	} catch (e: unknown) {
		error.value = (e as Error).message
		result.value = null
	} finally {
		busy.value = false
	}
}

watch(() => [props.project.id, props.isAdmin] as const, async ([id, admin]) => {
	result.value = null
	members.value = admin ? await api.members(id).catch(() => []) : []
	who.value = memberOptions.value[0] ?? null
}, { immediate: true })
</script>

<style scoped lang="scss">
.bimcde-result {
	display: grid;
	grid-template-columns: max-content 1fr;
	gap: var(--default-grid-baseline) calc(var(--default-grid-baseline) * 4);

	dt {
		color: var(--color-text-maxcontrast);
	}

	dd {
		margin: 0;
	}
}
</style>
