<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<main class="bimcde-page">
		<h2>{{ t('bimcde', 'New project') }}</h2>
		<NcNoteCard v-if="!config.canCreate" type="warning" :text="t('bimcde', 'You are not allowed to create projects.')" />
		<template v-else>
			<ol class="bimcde-steps" :aria-label="t('bimcde', 'Steps')">
				<li
					v-for="(s, i) in steps"
					:key="s"
					:aria-current="i === step ? 'step' : undefined"
					:class="{ 'bimcde-steps--done': i < step }">
					{{ s }}
				</li>
			</ol>

			<form v-if="step === 0" class="bimcde-wizard" @submit.prevent="next">
				<NcTextField
					v-model="code"
					:label="t('bimcde', 'Project code')"
					:error="code !== '' && !codeValid"
					:helperText="t('bimcde', '2 to 16 capital letters, digits or hyphens. It names the folders and cannot be changed later.')"
					required
					@update:modelValue="code = String($event).toUpperCase()" />
				<NcTextField v-model="name" :label="t('bimcde', 'Name')" required />
				<NcTextArea v-model="description" :label="t('bimcde', 'Description (optional)')" />
				<div class="bimcde-wizard__nav">
					<NcButton type="submit" variant="primary" :disabled="!step0Valid">
						{{ t('bimcde', 'Next') }}
					</NcButton>
				</div>
			</form>

			<form v-else-if="step === 1" class="bimcde-wizard" @submit.prevent="next">
				<fieldset>
					<legend>{{ t('bimcde', 'Folder structure') }}</legend>
					<NcCheckboxRadioSwitch
						v-for="tpl in config.templates"
						:key="tpl.id"
						v-model="template"
						type="radio"
						name="template"
						:value="tpl.id">
						{{ templateLabel(tpl.id) }}
					</NcCheckboxRadioSwitch>
				</fieldset>
				<div class="bimcde-wizard__nav">
					<NcButton @click="step--">
						{{ t('bimcde', 'Back') }}
					</NcButton>
					<NcButton type="submit" variant="primary">
						{{ t('bimcde', 'Next') }}
					</NcButton>
				</div>
			</form>

			<div v-else-if="step === 2" class="bimcde-wizard">
				<p>{{ t('bimcde', 'These task teams will be created. Each one gets its own work in progress folder.') }}</p>
				<ul class="bimcde-list">
					<li v-for="x in templateTeams" :key="x.code">
						{{ x.code }} – {{ x.name }} <span class="bimcde-muted">({{ t('bimcde', 'from the template') }})</span>
					</li>
					<li v-for="(x, i) in extraTeams" :key="'x' + x.code">
						{{ x.code }} – {{ x.name }}<template v-if="x.organization">
							({{ x.organization }})
						</template>
						<NcButton variant="tertiary" :aria-label="t('bimcde', 'Remove team {code}', { code: x.code })" @click="extraTeams.splice(i, 1)">
							{{ t('bimcde', 'Remove') }}
						</NcButton>
					</li>
				</ul>
				<form class="bimcde-form" @submit.prevent="addTeam">
					<NcTextField
						v-model="teamCode"
						:label="t('bimcde', 'Code (e.g. ELE)')"
						:error="teamCode !== '' && !teamCodeValid"
						:helperText="teamCode !== '' && !teamCodeValid ? t('bimcde', 'Capital letters, digits, - or _, up to 16 characters, not repeated.') : ''"
						@update:modelValue="teamCode = String($event).toUpperCase()" />
					<NcTextField v-model="teamName" :label="t('bimcde', 'Name')" />
					<NcTextField v-model="teamOrg" :label="t('bimcde', 'Organization (optional)')" />
					<div class="bimcde-form__actions">
						<NcButton type="submit" :disabled="!teamCodeValid || teamName.trim() === ''">
							{{ t('bimcde', 'Add team') }}
						</NcButton>
					</div>
				</form>
				<div class="bimcde-wizard__nav">
					<NcButton @click="step--">
						{{ t('bimcde', 'Back') }}
					</NcButton>
					<NcButton variant="primary" @click="next">
						{{ t('bimcde', 'Next') }}
					</NcButton>
				</div>
			</div>

			<div v-else-if="step === 3" class="bimcde-wizard">
				<p>{{ t('bimcde', 'You will be the administrator of the project. Add the other members now or later.') }}</p>
				<ul class="bimcde-list">
					<li v-for="(m, i) in members" :key="i">
						{{ m.principal.label }} – {{ roleLabel(m.role) }}<template v-if="m.teamCode">
							({{ m.teamCode }})
						</template>
						<NcButton variant="tertiary" :aria-label="t('bimcde', 'Remove {name}', { name: m.principal.label })" @click="members.splice(i, 1)">
							{{ t('bimcde', 'Remove') }}
						</NcButton>
					</li>
				</ul>
				<MemberForm :teams="allTeams" :submitLabel="t('bimcde', 'Add to the list')" @submit="(d) => members.push(d)" />
				<div class="bimcde-wizard__nav">
					<NcButton @click="step--">
						{{ t('bimcde', 'Back') }}
					</NcButton>
					<NcButton variant="primary" @click="next">
						{{ t('bimcde', 'Next') }}
					</NcButton>
				</div>
			</div>

			<div v-else class="bimcde-wizard">
				<dl class="bimcde-review">
					<dt>{{ t('bimcde', 'Project') }}</dt>
					<dd>{{ code }} – {{ name }}</dd>
					<dt>{{ t('bimcde', 'Folder structure') }}</dt>
					<dd>{{ templateLabel(template) }}</dd>
					<dt>{{ t('bimcde', 'Teams') }}</dt>
					<dd>{{ allTeams.map((x) => x.code).join(', ') }}</dd>
					<dt>{{ t('bimcde', 'Members') }}</dt>
					<dd>{{ n('bimcde', '%n member besides you', '%n members besides you', members.length) }}</dd>
				</dl>
				<ul v-if="progress.length" class="bimcde-list" aria-live="polite">
					<li v-for="(p, i) in progress" :key="i">
						{{ p }}
					</li>
				</ul>
				<NcNoteCard v-if="error" type="error" :text="error" />
				<div class="bimcde-wizard__nav">
					<NcButton :disabled="creating" @click="step--">
						{{ t('bimcde', 'Back') }}
					</NcButton>
					<NcButton variant="primary" :disabled="creating" @click="create">
						{{ t('bimcde', 'Create project') }}
					</NcButton>
				</div>
			</div>
		</template>
	</main>
</template>

<script setup lang="ts">
/**
 * Assistente de nova obra: dados → estrutura (template) → equipes → membros → revisão → criar.
 *
 * A criação chama a API em sequência: obra (o servidor cria pastas, grupos, shares e as equipes
 * do template, e coloca quem cria como administrador), equipes extras e participações. Se um
 * passo depois da obra falhar, a obra já existe: o assistente mostra o erro e leva à página dela,
 * onde o restante pode ser feito.
 */
import type { MemberDraft } from '../types.ts'

import { showError, showSuccess } from '@nextcloud/dialogs'
import { n, t } from '@nextcloud/l10n'
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcTextArea from '@nextcloud/vue/components/NcTextArea'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import MemberForm from '../components/MemberForm.vue'
import { api } from '../services/api.ts'
import { roleLabel } from '../services/labels.ts'
import { pageConfig, upsertProject } from '../services/store.ts'
import { PROJECT_CODE, TEAM_CODE } from '../services/validation.ts'

const router = useRouter()
const config = pageConfig()

const steps = [t('bimcde', 'Data'), t('bimcde', 'Structure'), t('bimcde', 'Teams'), t('bimcde', 'Members'), t('bimcde', 'Review')]
const step = ref(0)
const code = ref('')
const name = ref('')
const description = ref('')
const template = ref(config.templates.find((x) => x.id === 'iso-ptbr')?.id ?? config.templates[0]?.id ?? 'iso-ptbr')
const extraTeams = ref<{ code: string, name: string, organization: string }[]>([])
const teamCode = ref('')
const teamName = ref('')
const teamOrg = ref('')
const members = ref<MemberDraft[]>([])
const creating = ref(false)
const error = ref('')
const progress = ref<string[]>([])

const codeValid = computed(() => PROJECT_CODE.test(code.value))
const step0Valid = computed(() => codeValid.value && name.value.trim() !== '')
const templateTeams = computed(() => config.templates.find((x) => x.id === template.value)?.teams ?? [])
// ids negativos: equipes ainda não criadas (o MemberForm só precisa de um id único)
const allTeams = computed(() => [...templateTeams.value, ...extraTeams.value].map((x, i) => ({ id: -(i + 1), code: x.code, name: x.name })))
const teamCodeValid = computed(() => TEAM_CODE.test(teamCode.value) && !allTeams.value.some((x) => x.code === teamCode.value))

/**
 * Nome do template na interface.
 *
 * @param id id do template
 */
function templateLabel(id: string): string {
	switch (id) {
		case 'iso-ptbr': return t('bimcde', 'ISO 19650 – folder names in Portuguese')
		case 'iso-en': return t('bimcde', 'ISO 19650 – folder names in English')
		default: return id
	}
}

/** Avança um passo. */
function next(): void {
	if (step.value === 0 && !step0Valid.value) {
		return
	}
	step.value++
}

/** Acrescenta uma equipe extra à lista. */
function addTeam(): void {
	extraTeams.value.push({ code: teamCode.value, name: teamName.value.trim(), organization: teamOrg.value.trim() })
	teamCode.value = ''
	teamName.value = ''
	teamOrg.value = ''
}

/** Cria a obra, as equipes extras e as participações, nessa ordem. */
async function create(): Promise<void> {
	creating.value = true
	error.value = ''
	progress.value = []
	let projectId: number | null = null
	try {
		const p = await api.createProject({ code: code.value, name: name.value.trim(), template: template.value, description: description.value.trim() || undefined })
		projectId = p.id
		progress.value.push(t('bimcde', 'Project {code} created.', { code: p.code }))
		for (const x of extraTeams.value) {
			await api.addTeam(p.id, { code: x.code, name: x.name, organization: x.organization || undefined })
			progress.value.push(t('bimcde', 'Team {code} created.', { code: x.code }))
		}
		const fresh = await api.project(p.id)
		for (const m of members.value) {
			const teamId = m.teamCode ? (fresh.teams.find((x) => x.code === m.teamCode)?.id ?? null) : null
			await api.addMember(p.id, { principalType: m.principal.type, principalId: m.principal.id, role: m.role, teamId })
			progress.value.push(t('bimcde', '{name} added.', { name: m.principal.label }))
		}
		upsertProject(await api.project(p.id))
		showSuccess(t('bimcde', 'Project {code} created.', { code: p.code }))
		router.push({ path: `/projects/${p.id}` })
	} catch (e: unknown) {
		error.value = (e as Error).message
		if (projectId !== null) {
			// a obra existe: o restante pode ser feito na página dela
			showError(t('bimcde', 'The project was created, but not everything was set up: {error}', { error: error.value }))
			upsertProject(await api.project(projectId))
			router.push({ path: `/projects/${projectId}` })
		}
	} finally {
		creating.value = false
	}
}
</script>

<style scoped lang="scss">
.bimcde-steps {
	display: flex;
	flex-wrap: wrap;
	gap: calc(var(--default-grid-baseline) * 4);
	margin-block-end: calc(var(--default-grid-baseline) * 4);
	list-style: decimal inside;
	color: var(--color-text-maxcontrast);

	li[aria-current='step'] {
		color: var(--color-main-text);
		font-weight: bold;
	}
}

.bimcde-wizard {
	display: flex;
	flex-direction: column;
	gap: calc(var(--default-grid-baseline) * 3);
	max-width: 700px;

	fieldset {
		border: none;
		padding: 0;
	}

	&__nav {
		display: flex;
		gap: calc(var(--default-grid-baseline) * 2);
	}
}

.bimcde-list {
	list-style: disc inside;
}

.bimcde-review {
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
