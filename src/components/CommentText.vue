<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<p class="bimcde-comment-text">
		<template v-for="(s, i) in segments" :key="i">
			<span v-if="s.mention !== null" class="bimcde-mention">{{ names[s.mention] ?? s.text }}</span>
			<template v-else>
				{{ s.text }}
			</template>
		</template>
	</p>
</template>

<script setup lang="ts">
/**
 * Texto de um comentário. Nunca é interpretado como HTML: cada trecho entra como texto e as
 * menções (`@usuario`) ganham destaque, com o nome de exibição quando a conta é conhecida.
 */
import { computed } from 'vue'
import { splitMentions } from '../services/mentions.ts'

const props = defineProps<{
	text: string
	/** id da conta → nome de exibição */
	names?: Record<string, string>
}>()

const segments = computed(() => splitMentions(props.text))
const names = computed(() => Object.fromEntries(Object.entries(props.names ?? {}).map(([id, name]) => [id, '@' + name])))
</script>

<style scoped>
.bimcde-comment-text {
	white-space: pre-wrap;
	overflow-wrap: anywhere;
	margin: 0;
}

.bimcde-mention {
	background: var(--color-primary-element-light);
	color: var(--color-primary-element-light-text);
	border-radius: var(--border-radius-small, 4px);
	padding: 0 4px;
}
</style>
