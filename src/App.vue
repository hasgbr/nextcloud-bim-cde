<!--
  - SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
  - SPDX-License-Identifier: AGPL-3.0-or-later
-->
<template>
	<NcContent appName="bimcde">
		<NcAppContent>
			<div class="bimcde-home">
				<h2 class="bimcde-home__title">
					{{ t('bimcde', 'Common Data Environment') }}
				</h2>
				<p>{{ t('bimcde', 'Projects, task teams and information containers will be listed here.') }}</p>
			</div>
		</NcAppContent>
	</NcContent>
</template>

<script setup lang="ts">
/**
 * Raiz da SPA. Nesta etapa (0.5) só exibe o título; a navegação por obras entra na 1.7.
 */
import { t } from '@nextcloud/l10n'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcContent from '@nextcloud/vue/components/NcContent'
</script>

<style scoped lang="scss">
.bimcde-home {
	padding: calc(var(--default-grid-baseline) * 4);
	padding-inline-start: calc(var(--default-clickable-area) + var(--default-grid-baseline) * 4);

	&__title {
		margin-block: 0 calc(var(--default-grid-baseline) * 2);
	}
}
</style>
