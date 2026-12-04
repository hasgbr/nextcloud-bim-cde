/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { defineConfig, devices } from '@playwright/test'

/**
 * Testes e2e contra a instância de dev (dev/setup-nextcloud.sh + dev/seed.sh).
 * A senha das contas de teste vem de DEV_USER_PASS (arquivo ~/.nc-dev-credentials).
 */
export default defineConfig({
	testDir: './tests/e2e',
	fullyParallel: false,
	workers: 1,
	retries: process.env.CI ? 1 : 0,
	reporter: [['list']],
	use: {
		baseURL: process.env.NC_URL ?? 'http://localhost:8080',
		trace: 'off',
		screenshot: 'only-on-failure',
	},
	projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
})
