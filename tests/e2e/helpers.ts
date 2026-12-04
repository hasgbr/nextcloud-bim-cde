/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Page } from '@playwright/test'

/** Senha das contas de dev (dev/seed.sh). */
export function devPassword(): string {
	const pass = process.env.DEV_USER_PASS
	if (!pass) {
		throw new Error('Defina DEV_USER_PASS (veja ~/.nc-dev-credentials)')
	}
	return pass
}

/**
 * Faz login pelo formulário padrão do Nextcloud.
 *
 * @param page página do Playwright
 * @param user uid da conta de dev
 */
export async function login(page: Page, user: string): Promise<void> {
	await page.goto('/login')
	await page.locator('#user').fill(user)
	await page.locator('#password').fill(devPassword())
	await page.locator('button[type="submit"]').first().click()
	await page.waitForURL((url) => !url.pathname.includes('/login'))
}
