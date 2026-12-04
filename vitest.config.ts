/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import vue from '@vitejs/plugin-vue'
import { defineConfig } from 'vitest/config'

export default defineConfig({
	plugins: [vue()],
	test: {
		environment: 'jsdom',
		include: ['src/**/*.spec.ts', 'tests/js/**/*.spec.ts'],
		server: {
			deps: {
				// @nextcloud/vue publica CSS importado pelos componentes
				inline: [/@nextcloud\/vue/],
			},
		},
		css: false,
	},
})
