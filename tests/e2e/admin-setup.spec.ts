/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

/**
 * Administração › CDE BIM (instalação assistida). Só leitura: as ações que alteram a conta de serviço
 * e a configuração são cobertas pelos testes do servidor e do componente.
 */
test.describe('administração › configuração inicial', () => {
	test('o administrador vê os três itens e a conta de serviço', async ({ page }) => {
		const pass = process.env.ADMIN_PASS
		test.skip(!pass, 'Defina ADMIN_PASS (veja ~/.nc-dev-credentials)')
		await page.goto('/login')
		await page.locator('#user').fill(process.env.ADMIN_USER ?? 'admin')
		await page.locator('#password').fill(pass as string)
		await page.locator('button[type="submit"]').first().click()
		await page.waitForURL((url) => !url.pathname.includes('/login'))

		await page.goto('/index.php/settings/admin/bimcde')
		const section = page.locator('[data-cy=admin-setup]')
		await expect(section).toBeVisible()
		await expect(section.locator('[data-cy=setup-account]')).toBeVisible()
		await expect(section.locator('[data-cy=setup-creators]')).toBeVisible()
		await expect(section.locator('[data-cy=setup-retention]')).toBeVisible()
		await expect(page.locator('[data-cy=setup-error]')).toHaveCount(0)
	})

	test('um usuário comum não abre a página de administração', async ({ page }) => {
		await login(page, 'arq1')
		const res = await page.goto('/index.php/settings/admin/bimcde')
		expect(res?.status()).toBeGreaterThanOrEqual(400)
		await expect(page.locator('[data-cy=admin-setup]')).toHaveCount(0)
	})
})
