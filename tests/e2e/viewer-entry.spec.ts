/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Page } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync } from 'node:fs'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 2.5: pontos de entrada do visualizador: a ação "Abrir no visualizador BIM" na lista do
 * Files (só para IFC/PDF/imagem dentro de uma obra) e o botão "Abrir modelo federado" da obra.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const SHOTS = 'docs/test-reports/img'
const WIP = `CDE/${CODE} – Em andamento – ARQ`
const ids: Record<string, number> = {}

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function put(user: string, path: string, data: Buffer | string): Promise<number> {
	const ctx = await playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: user, password: devPassword() } })
	const url = `/remote.php/dav/files/${user}/${path.split('/').map(encodeURIComponent).join('/')}`
	const res = await ctx.put(url, { data })
	expect(res.status()).toBeLessThan(300)
	await ctx.dispose()
	return Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
}

/** Abre o menu de ações da linha `name` na pasta `dir` e devolve o texto das ações. */
async function openRowMenu(page: Page, dir: string, name: string): Promise<void> {
	await page.goto(`/index.php/apps/files/?dir=${encodeURIComponent(dir)}`)
	const row = page.locator(`tr[data-cy-files-list-row-name="${name}"]`)
	await row.waitFor()
	await page.waitForLoadState('networkidle')
	await row.getByRole('button', { name: /Ações|Actions/ }).click()
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E pontos de entrada')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'ele1', 'team_member', '--team=ARQ')
	ids.pdf = await put('arq1', `${WIP}/prancha.pdf`, readFileSync('tests/fixtures/pdf/OBR1-ARQ-ZZ-00-DR-A-0001.pdf'))
	ids.ifc = await put('arq1', `${WIP}/arquitetura.ifc`, readFileSync('tests/fixtures/ifc/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc'))
	await put('arq1', `${WIP}/notas.txt`, 'texto')
	await put('arq1', `e2e-entry-${CODE}.pdf`, readFileSync('tests/fixtures/pdf/OBR1-ARQ-ZZ-00-DR-A-0001.pdf'))
	mkdirSync(SHOTS, { recursive: true })
})

test.afterAll(async () => {
	const ctx = await playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: 'arq1', password: devPassword() } })
	await ctx.delete(`/remote.php/dav/files/arq1/e2e-entry-${CODE}.pdf`)
	await ctx.dispose()
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-entry'], { encoding: 'utf8' })
})

test('Files: "Abrir no visualizador BIM" abre o PDF da obra em nova aba (arq1, inglês)', async ({ page }) => {
	await login(page, 'arq1')
	await openRowMenu(page, `/${WIP}`, 'prancha.pdf')
	const action = page.getByRole('menuitem', { name: 'Open in BIM viewer' })
	await expect(action).toBeVisible()
	await page.screenshot({ path: `${SHOTS}/2.5-acao-files.png` })
	const [popup] = await Promise.all([page.waitForEvent('popup'), action.click()])
	await expect(popup).toHaveURL(new RegExp(`/apps/bimcde/viewer\\?files=${ids.pdf}$`))
	const root = popup.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-pdf-state', 'ready', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-pdf-mode', 'pdf')
	await expect(root).toHaveAttribute('data-pages', '2')
})

test('Files: o IFC abre o 3D (ele1, português)', async ({ page }) => {
	await login(page, 'ele1')
	await openRowMenu(page, `/${WIP}`, 'arquitetura.ifc')
	const action = page.getByRole('menuitem', { name: 'Abrir no visualizador BIM' })
	await expect(action).toBeVisible()
	const [popup] = await Promise.all([page.waitForEvent('popup'), action.click()])
	const root = popup.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-models', '1', { timeout: 60_000 })
})

test('Files: a ação não aparece para texto nem para arquivo fora de obra', async ({ page }) => {
	await login(page, 'arq1')
	await openRowMenu(page, `/${WIP}`, 'notas.txt')
	await expect(page.getByRole('menuitem', { name: /Details|Detalhes/ }).first()).toBeVisible()
	await expect(page.getByRole('menuitem', { name: 'Open in BIM viewer' })).toHaveCount(0)
	await openRowMenu(page, '/', `e2e-entry-${CODE}.pdf`)
	await expect(page.getByRole('menuitem', { name: /Details|Detalhes/ }).first()).toBeVisible()
	await expect(page.getByRole('menuitem', { name: 'Open in BIM viewer' })).toHaveCount(0)
})

test('Obra: "Abrir modelo federado" abre o visualizador com a lista de modelos da obra', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto('/index.php/apps/bimcde/')
	await page.getByRole('link', { name: new RegExp(CODE) }).first().click()
	const button = page.getByRole('link', { name: 'Open federated model' })
	await expect(button).toBeVisible()
	await expect(button).toHaveAttribute('href', new RegExp(`project=${CODE}$`))
	await page.screenshot({ path: `${SHOTS}/2.5-obra.png` })
	const [popup] = await Promise.all([page.waitForEvent('popup'), button.click()])
	const root = popup.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
	const models = popup.locator('[data-panel="models"]')
	await expect(models.locator(`li[data-file-id="${ids.ifc}"]`)).toBeVisible({ timeout: 30_000 })
	await models.locator(`input[data-file-id="${ids.ifc}"]`).check()
	await expect(root).toHaveAttribute('data-models', '1', { timeout: 60_000 })
})
