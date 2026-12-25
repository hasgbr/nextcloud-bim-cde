<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent appName="bimcde">
		<NcAppNavigation :aria-label="t('bimcde', 'Projects')">
			<template #search>
				<NcAppNavigationNew
					v-if="config.canCreate"
					:text="t('bimcde', 'New project')"
					@click="router.push({ name: 'new' })">
					<template #icon>
						<NcIconSvgWrapper :path="mdiPlus" />
					</template>
				</NcAppNavigationNew>
			</template>
			<template #list>
				<NcAppNavigationItem
					:name="t('bimcde', 'All projects')"
					:to="{ name: 'projects' }">
					<template #icon>
						<NcIconSvgWrapper :path="mdiViewGrid" />
					</template>
				</NcAppNavigationItem>
				<NcAppNavigationItem
					v-for="p in store.projects"
					:key="p.id"
					:name="`${p.code} – ${p.name}`"
					:to="{ path: `/projects/${p.id}` }">
					<template #icon>
						<NcIconSvgWrapper :path="p.mode === 'legacy' ? mdiFolderAlert : mdiOfficeBuilding" />
					</template>
				</NcAppNavigationItem>
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<RouterView />
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
/**
 * Raiz da SPA: navegação lateral com as obras do usuário e a área de conteúdo das rotas.
 */
import { mdiFolderAlert, mdiOfficeBuilding, mdiPlus, mdiViewGrid } from '@mdi/js'
import { t } from '@nextcloud/l10n'
import { onMounted } from 'vue'
import { RouterView, useRouter } from 'vue-router'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcAppNavigationNew from '@nextcloud/vue/components/NcAppNavigationNew'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import { loadProjects, pageConfig, store } from './services/store.ts'

const router = useRouter()
const config = pageConfig()

onMounted(loadProjects)
</script>

<style lang="scss">
/* Estilos comuns das páginas do app (sem escopo de propósito: usados por todas as views). */
.bimcde-page {
	padding: calc(var(--default-grid-baseline) * 4);
	padding-inline-start: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 4);
	max-width: 1200px;

	h2 {
		margin-block: 0 calc(var(--default-grid-baseline) * 2);
	}

	h3 {
		margin-block: calc(var(--default-grid-baseline) * 4) calc(var(--default-grid-baseline) * 2);
	}
}

.bimcde-table {
	width: 100%;
	border-collapse: collapse;

	th,
	td {
		padding: calc(var(--default-grid-baseline) * 2);
		border-block-end: 1px solid var(--color-border);
		text-align: start;
		vertical-align: top;
	}

	th {
		color: var(--color-text-maxcontrast);
		font-weight: normal;
	}
}

.bimcde-date {
	display: flex;
	flex-direction: column;
	gap: 2px;
}

.bimcde-form {
	display: flex;
	flex-wrap: wrap;
	align-items: flex-end;
	gap: calc(var(--default-grid-baseline) * 2);
	margin-block: calc(var(--default-grid-baseline) * 2);

	/* Campos não precisam da largura da página inteira; tabelas, avisos e textos longos sim. */
	> * {
		flex: 1 1 200px;
		max-width: 480px;
	}

	> table,
	> .bimcde-table,
	> .bimcde-table-scroll,
	> .notecard,
	> .textarea,
	> fieldset {
		flex-basis: 100%;
		max-width: none;
	}

	> .bimcde-form__actions {
		flex: 0 0 auto;
		max-width: none;
	}
}

/* Grupos de botões lado a lado: espaço entre eles (sem isso ficam colados). */
.bimcde-form__actions,
.bimcde-wizard__nav,
.bimcde-issue__comment-actions,
.bimcde-packages__actions {
	display: flex;
	flex-wrap: wrap;
	align-items: center;
	gap: calc(var(--default-grid-baseline) * 2);
}

/* Botões dentro de células de tabela (ex.: aprovar/rejeitar, subir/descer/remover). */
.bimcde-table td > .button-vue {
	margin-inline-end: calc(var(--default-grid-baseline) * 2);
	margin-block-end: var(--default-grid-baseline);
}

.bimcde-muted {
	color: var(--color-text-maxcontrast);
}

/* o botão fica do tamanho do texto, ao lado do seletor de conta, e não estica como um campo */
.bimcde-form .bimcde-form__self {
	flex: 0 0 auto;
	max-width: none;
}

/* tabelas largas rolam dentro da própria área, em vez de cortar a coluna da direita */
.bimcde-table-scroll {
	overflow-x: auto;
	max-width: 100%;
}

/* Rótulo acima do campo (rótulo + select/textarea nativos), como nos campos do Nextcloud. */
.bimcde-field {
	display: flex;
	flex-direction: column;
	gap: var(--default-grid-baseline);
	min-width: 0;

	> span {
		color: var(--color-text-maxcontrast);
	}

	select,
	textarea,
	input:not([type='file'], [type='checkbox'], [type='radio']) {
		width: 100%;
		margin: 0;
	}
}

/* Campo sozinho em uma linha (ex.: delimitador): não estica até a largura da página. */
.bimcde-field--compact {
	align-self: flex-start;
	flex: 0 0 auto;
	width: min(100%, 240px);
}

/* Campo de arquivo com o botão no estilo dos botões do Nextcloud. */
/* Seletor repetido de propósito: o CSS global do Nextcloud (input:not(...)) tem especificidade igual ou maior. */
input.bimcde-file.bimcde-file {
	width: auto;
	max-width: 100%;
	height: auto;
	min-height: 0;
	margin: 0;
	padding: 0;
	border: none;
	border-radius: 0;
	background: none;
	color: var(--color-text-maxcontrast);

	&::file-selector-button {
		min-height: var(--default-clickable-area);
		margin-inline-end: calc(var(--default-grid-baseline) * 2);
		padding-inline: calc(var(--default-grid-baseline) * 4);
		border: none;
		border-radius: var(--border-radius-element);
		background-color: var(--color-primary-element-light);
		color: var(--color-primary-element-light-text);
		font-family: inherit;
		font-size: inherit;
		font-weight: bold;
		cursor: pointer;
	}

	&::file-selector-button:hover {
		background-color: var(--color-primary-element-light-hover);
	}
}
</style>
