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
 * Etapa 5.5: decisão B pela interface. Um contêiner compartilhado entra num pacote montado por `coord1`
 * (parte fornecedora líder), que o envia e o autoriza; `contratante1` (parte requerente) aceita e o pacote
 * fica publicado, com o relatório em PDF para baixar. O leitor não vê a aba.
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

/** Chama a API interna com a sessão da página (token CSRF do cabeçalho). */
async function appApi(page: Page, method: string, path: string, body?: unknown): Promise<{ status: number, json: Record<string, unknown> }> {
	return page.evaluate(async ({ method, url, body }) => {
		const res = await fetch(url, {
			method,
			headers: { 'Content-Type': 'application/json', requesttoken: document.head.dataset.requesttoken ?? '' },
			body: body === undefined ? undefined : JSON.stringify(body),
		})
		return { status: res.status, json: await res.json() }
	}, { method, url: `/index.php/apps/bimcde/api/v1/projects/${projectId}${path}`, body })
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E pacotes')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'arq_lider', 'team_lead', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'coord1', 'lead')
	occ('bimcde:member:add', CODE, 'contratante1', 'appointing')
	occ('bimcde:member:add', CODE, 'leitor1', 'reader')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
	const arq = await dav('arq1')
	const put = await arq.put(`/remote.php/dav/files/arq1/${WIP_DIR.split('/').map(encodeURIComponent).join('/')}/${encodeURIComponent(NAME)}`, { data: 'prancha de teste' })
	expect(put.status()).toBeLessThan(300)
	await arq.dispose()
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-criadores'], { encoding: 'utf8' })
})

test('prepara um contêiner compartilhado (decisão A pela API)', async ({ page }) => {
	const arq = await dav('arq1')
	const prop = await arq.fetch(`/remote.php/dav/files/arq1/${WIP_DIR.split('/').map(encodeURIComponent).join('/')}/${encodeURIComponent(NAME)}`, {
		method: 'PROPFIND',
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const fileId = Number(/<oc:fileid>(\d+)<\/oc:fileid>/.exec(await prop.text())?.[1])
	expect(fileId).toBeGreaterThan(0)
	await arq.dispose()

	await login(page, 'arq1')
	const sent = await appApi(page, 'POST', '/reviews', { fileId, suitability_code: 'coordination', title: 'Planta baixa térreo' })
	expect(sent.status).toBe(201)
	await page.context().clearCookies()
	await login(page, 'arq_lider')
	const approved = await appApi(page, 'POST', `/reviews/${sent.json.id}/approve`)
	expect(approved.status).toBe(200)
})

test('a coordenação monta, envia e autoriza o pacote inteiro', async ({ page }) => {
	await login(page, 'coord1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/packages`)
	await page.locator('[data-cy="package-new"]').click()
	await page.getByRole('dialog').getByRole('textbox').first().fill('Entrega do projeto básico')
	await page.getByRole('dialog').getByText(NAME.replace('.pdf', '')).click()
	await page.locator('[data-cy="package-save"]').click()
	const card = page.locator('[data-cy="package-card"]')
	await expect(card).toHaveCount(1)
	await expect(card).toContainText(NAME.replace('.pdf', ''))
	await card.locator('[data-cy="package-submit"]').click()
	await expect(card.locator('[data-cy="package-authorize"]')).toBeVisible()
	await expect(card.locator('[data-cy="package-accept"]')).toHaveCount(0) // a aceitação é da parte requerente
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.5-package-submitted.png` })
	}
	await card.locator('[data-cy="package-authorize"]').click()
	await page.getByRole('dialog').getByRole('textbox').fill('Conferido')
	await page.locator('[data-cy="package-confirm"]').click()
	await expect(card.locator('[data-cy="package-authorize"]')).toHaveCount(0)
	await expect(card.locator('[data-cy="package-report"]')).toBeVisible()
})

test('a parte requerente aceita e o pacote fica publicado', async ({ page }) => {
	await login(page, 'contratante1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/packages`)
	const card = page.locator('[data-cy="package-card"]')
	await expect(card.locator('[data-cy="package-authorize"]')).toHaveCount(0)
	await card.locator('[data-cy="package-accept"]').click()
	await page.locator('[data-cy="package-confirm"]').click()
	await expect(card.locator('[data-cy="package-status"]')).toContainText(/Aceito e publicado|Accepted and published/)
	await expect(card).toContainText(/P01/)

	// o relatório é baixado pelo próprio link da tela, como faz o usuário
	const [download] = await Promise.all([page.waitForEvent('download'), card.locator('[data-cy="package-report"]').click()])
	const path = await download.path()
	expect(download.suggestedFilename()).toMatch(/\.pdf$/)
	expect(readFileSync(path).subarray(0, 4).toString()).toBe('%PDF')

	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')).toEqual([])
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.5-package-accepted.png` })
	}
})

test('o leitor não vê a aba de pacotes', async ({ page }) => {
	await login(page, 'leitor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/members`)
	await expect(page.getByRole('link', { name: /^(Pacotes|Packages)$/ })).toHaveCount(0)
})
