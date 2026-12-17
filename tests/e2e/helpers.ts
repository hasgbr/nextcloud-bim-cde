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

/**
 * Abre uma obra pelo cartão da lista de obras. Não usar `getByText(CODE).first()`: o código também
 * aparece em avisos do Nextcloud (ex.: "você foi adicionado à obra <strong>CODE</strong>") que ficam
 * ocultos antes da lista no DOM, e o clique esperava 30 s por um elemento invisível (LESSONS [CI]).
 */
export async function openProject(page: Page, code: string): Promise<void> {
	await page.locator('.bimcde-card', { hasText: code }).first().click()
}
