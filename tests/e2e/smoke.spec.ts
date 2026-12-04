/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

test.describe('smoke', () => {
	test('usuário en vê o app em inglês', async ({ page }) => {
		await login(page, 'arq1') // idioma en (dev/seed.sh)
		await page.goto('/index.php/apps/bimcde/')
		await expect(page.getByRole('heading', { name: 'Common Data Environment' })).toBeVisible()
	})

	test('usuário pt_BR vê o app em português', async ({ page }) => {
		await login(page, 'ele1') // idioma pt_BR
		await page.goto('/index.php/apps/bimcde/')
		await expect(page.getByRole('heading', { name: 'Ambiente Comum de Dados' })).toBeVisible()
	})

	test('sem login redireciona para a tela de login', async ({ page }) => {
		await page.goto('/index.php/apps/bimcde/')
		await expect(page).toHaveURL(/\/login/)
	})
})
