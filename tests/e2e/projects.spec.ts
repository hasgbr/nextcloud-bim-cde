import type { Page } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login } from './helpers.ts'

/**
 * Etapa 1.7: fluxo da interface de obras (assistente, equipes, membros, permissões, auditoria).
 * Cria a obra `E2E<hex>` e a remove no fim (dev/tools/e2e-cleanup.sh); nunca mexe em `Obra Legada`.
 */
const GROUP = 'bimcdee2e-criadores'
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const SHOTS = process.env.BIMCDE_SHOTS ?? ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function shot(page: Page, name: string): Promise<void> {
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/1.7-${name}.png`, fullPage: false })
	}
}

async function serious(page: Page): Promise<unknown[]> {
	const r = await new AxeBuilder({ page }).include('#content').analyze()
	return r.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
	try {
		occ('group:add', GROUP)
	} catch {
		// já existe
	}
	occ('group:adduser', GROUP, 'gestor1')
	occ('config:app:set', 'bimcde', 'project_creators', '--type=array', `--value=${JSON.stringify([GROUP])}`)
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, GROUP], { encoding: 'utf8' })
})

test('gestor1 (pt_BR) cria a obra pelo assistente', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto('/index.php/apps/bimcde/')
	await expect(page.getByRole('heading', { name: 'Ambiente Comum de Dados' })).toBeVisible()
	await page.getByRole('button', { name: 'Nova obra' }).click()
	await shot(page, 'pt-wizard-dados')

	await page.getByLabel('Código da obra').fill(CODE)
	await page.getByLabel('Nome', { exact: true }).fill('Obra de teste E2E')
	await page.getByRole('button', { name: 'Avançar' }).click()
	await page.getByRole('button', { name: 'Avançar' }).click() // estrutura
	// equipe extra
	await page.getByLabel('Código (ex.: ELE)').fill('MEC')
	await page.getByLabel('Nome', { exact: true }).fill('Mecânica')
	await page.getByRole('button', { name: 'Adicionar equipe' }).click()
	await expect(page.getByText('MEC – Mecânica')).toBeVisible()
	await shot(page, 'pt-wizard-equipes')
	await page.getByRole('button', { name: 'Avançar' }).click()
	await page.getByRole('button', { name: 'Avançar' }).click() // sem membros
	await page.getByRole('button', { name: 'Criar obra' }).click()

	await expect(page.getByRole('heading', { name: new RegExp(CODE) })).toBeVisible({ timeout: 60_000 })
	await shot(page, 'pt-obra')
})

test('gestor1 adiciona ele1 como membro da equipe ELE', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto('/index.php/apps/bimcde/')
	await page.getByRole('link', { name: new RegExp(CODE) }).first().click()
	await page.getByRole('link', { name: 'Membros' }).click()
	await page.getByLabel('Conta ou grupo').first().fill('ele1')
	await page.getByRole('option', { name: /ele1/ }).first().click()
	await page.getByLabel('Papel').click()
	await page.getByRole('option', { name: 'Membro da equipe de tarefa' }).click()
	await page.getByLabel('Equipe', { exact: true }).click()
	await page.getByRole('option', { name: /ELE/ }).first().click()
	await page.getByRole('button', { name: 'Adicionar membro' }).click()
	await expect(page.getByRole('cell', { name: 'Eletricista Exemplo', exact: true })).toBeVisible()
	await shot(page, 'pt-membros')

	await page.getByRole('link', { name: 'Permissões' }).click()
	await expect(page.getByRole('region', { name: 'Permissões por papel e área' })).toBeVisible()
	await expect(page.getByRole('table').first()).toBeVisible()
	await shot(page, 'pt-permissoes')
	expect(await serious(page)).toEqual([])

	await page.getByRole('link', { name: 'Auditoria' }).click()
	await expect(page.getByRole('table')).toBeVisible()
	await shot(page, 'pt-auditoria')
	expect(await serious(page)).toEqual([])
})

test('ele1 vê a obra e não pode administrar', async ({ page }) => {
	await login(page, 'ele1')
	await page.goto('/index.php/apps/bimcde/')
	await expect(page.getByRole('button', { name: 'Nova obra' })).toHaveCount(0)
	await page.getByRole('link', { name: new RegExp(CODE) }).first().click()
	await page.getByRole('link', { name: 'Membros' }).click()
	await expect(page.getByRole('heading', { name: 'Adicionar membro' })).toHaveCount(0)
	await expect(page.getByRole('link', { name: 'Auditoria' })).toHaveCount(0)
	await shot(page, 'pt-ele1')
	expect(await serious(page)).toEqual([])
})

test('arq1 (en) não vê a obra sem participação, e a interface é em inglês', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto('/index.php/apps/bimcde/')
	await expect(page.getByRole('heading', { name: 'Common Data Environment' })).toBeVisible()
	await expect(page.getByText(CODE)).toHaveCount(0)
	await shot(page, 'en-lista')
})
