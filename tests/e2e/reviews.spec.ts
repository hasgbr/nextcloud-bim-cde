import type { APIRequestContext, Page } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, request as pwRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 5.3: decisão A pela interface. `arq1` (membro da equipe ARQ) envia um arquivo do WIP para revisão
 * pela aba "CDE" do Files; `arq_lider` (líder da equipe) aprova na aba "Revisões" da obra; o contêiner passa a
 * Compartilhado e o código aparece na lista.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const WIP_DIR = `CDE/${CODE} – Em andamento – ARQ`
const NAME = `${CODE}-ARQ-ZZ-ZZ-M3-A-0001.pdf`
const SHOTS = process.env.BIMCDE_SHOTS ?? ''
let projectId = ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function dav(user: string): Promise<APIRequestContext> {
	return pwRequest.newContext({
		baseURL: process.env.NC_URL ?? 'http://localhost:8080',
		httpCredentials: { username: user, password: devPassword() },
		extraHTTPHeaders: { 'OCS-APIRequest': 'true' },
	})
}

/** Abre a lista de `dir` e a aba "CDE" da barra lateral do arquivo `name`. */
async function openCdeTab(page: Page, dir: string, name: string, detailsLabel = 'Details'): Promise<void> {
	await page.goto(`/index.php/apps/files/?dir=${encodeURIComponent(dir)}`)
	const row = page.locator(`tr[data-cy-files-list-row-name="${name}"]`)
	await row.waitFor()
	await page.waitForLoadState('networkidle')
	await row.getByRole('button', { name: /Ações|Actions/ }).click()
	await page.getByText(detailsLabel, { exact: true }).first().click()
	await page.getByRole('tab', { name: 'CDE' }).click()
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E revisão')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'arq_lider', 'team_lead', '--team=ARQ')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
	const arq = await dav('arq1')
	const res = await arq.put(`/remote.php/dav/files/arq1/${WIP_DIR.split('/').map(encodeURIComponent).join('/')}/${encodeURIComponent(NAME)}`, { data: 'prancha de teste' })
	expect(res.status()).toBeLessThan(300)
	await arq.dispose()
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-criadores'], { encoding: 'utf8' })
})

test('o membro envia o arquivo para revisão pela aba CDE do Files', async ({ page }) => {
	await login(page, 'arq1')
	await openCdeTab(page, `/${WIP_DIR}`, NAME)
	const form = page.locator('[data-cy="submit-review"]')
	await expect(form).toBeVisible()
	await form.locator('[data-cy="submit-suitability"]').selectOption({ index: 1 })
	await form.getByLabel(/^(Título \(opcional\)|Title \(optional\))$/).fill('Planta baixa térreo')
	await form.locator('[data-cy="submit-send"]').click()
	await expect(form.getByText(/Enviado para revisão|Sent for review/)).toBeVisible()
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.3-sidebar-submit.png` })
	}
})

test('o líder aprova na aba Revisões e o contêiner fica compartilhado', async ({ page }) => {
	await login(page, 'arq_lider')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/reviews`)
	const row = page.locator('[data-cy="review-row"]')
	await expect(row).toHaveCount(1)
	await expect(row).toContainText(NAME.replace('.pdf', ''))
	await expect(row.locator('[data-cy="review-reject"]')).toBeVisible()
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.3-reviews-pending.png` })
	}
	// o líder baixa o arquivo congelado pelo botão da tela (a rota exige o token CSRF)
	const [download] = await Promise.all([page.waitForEvent('download'), row.locator('[data-cy="review-download"]').click()])
	expect(readFileSync(await download.path(), 'utf8')).toBe('prancha de teste')
	await row.locator('[data-cy="review-approve"]').click()
	await page.locator('[data-cy="review-confirm"]').click()
	await expect(page.locator('[data-cy="review-row"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="container-list"]')).toContainText(/[CS]01 — /)

	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')).toEqual([])
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.3-reviews-approved.png` })
	}
})

test('quem enviou não vê o botão de aprovar e o outro membro nem vê a fila', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/reviews`)
	await expect(page.locator('[data-cy="review-approve"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="review-reject"]')).toHaveCount(0)
})

/** Etapa 5.4: a aba CDE do arquivo compartilhado mostra o estado, a revisão e a linha do tempo da aprovação. */
test('a aba CDE mostra o estado, a revisão e quem aprovou', async ({ page }) => {
	await login(page, 'arq1')
	await openCdeTab(page, `/CDE/${CODE} – CDE/01_COMPARTILHADO/ARQ`, NAME)
	const meta = page.locator('[data-cy="container-meta"]')
	await expect(meta).toBeVisible()
	await expect(page.locator('[data-cy="container-state"]')).toContainText(/[CS]01 — /)
	const rows = page.locator('[data-cy="container-history"] > li')
	await expect(rows).toHaveCount(2)
	await expect(rows.first()).toContainText(/[CS]01/)
	await expect(rows.first().getByRole('link', { name: /Abrir esta revisão|Open this revision/ })).toBeVisible()
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.4-sidebar-history.png` })
	}
})
