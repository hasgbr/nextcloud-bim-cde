import type { APIRequestContext, Page } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, request as pwRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 5.6: arquivamento, retenção e encerramento pela interface. O administrador define o prazo de
 * retenção, arquiva um contêiner compartilhado e encerra a obra; a líder de equipe vê a aba só para leitura.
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
	occ('bimcde:project:create', CODE, 'Obra de teste E2E arquivo')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'arq_lider', 'team_lead', '--team=ARQ')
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

test('a líder de equipe vê a retenção sem os controles do administrador', async ({ page }) => {
	await login(page, 'arq_lider')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/archive`)
	await expect(page.getByRole('heading', { name: /Arquivo e retenção|Archive and retention/ })).toBeVisible()
	await expect(page.locator('[data-cy="retention-save"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="archive-start"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="close-start"]')).toHaveCount(0)
})

test('o administrador define a retenção e arquiva o contêiner', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/archive`)
	await page.locator('[data-cy="retention-years"]').fill('5')
	await page.locator('[data-cy="retention-save"]').click()
	await expect(page.locator('[data-cy="retention-years"]')).toHaveValue('5')

	const row = page.locator('[data-cy="archive-row"]')
	await expect(row).toHaveCount(1)
	await row.locator('[data-cy="archive-start"]').click()
	await page.locator('[data-cy="archive-reason"]').fill('Fim da fase')
	await page.locator('[data-cy="archive-confirm"]').click()
	await expect(page.locator('[data-cy="archive-row"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="retention-table"]')).toContainText(NAME.replace('.pdf', ''))
	await expect(page.locator('[data-cy="retention-table"]')).toContainText('ARQ')

	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')).toEqual([])
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.6-archive.png` })
	}
})

test('o administrador encerra a obra e ninguém mais escreve', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/archive`)
	await page.locator('[data-cy="close-start"]').click()
	await page.locator('[data-cy="close-reason"]').fill('Obra concluída')
	await page.locator('[data-cy="close-confirm"]').click()
	await expect(page.locator('[data-cy="closed-info"]')).toContainText('Obra concluída')
	await expect(page.locator('[data-cy="close-start"]')).toHaveCount(0)
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.6-closed.png` })
	}

	// o membro da equipe não consegue mais gravar no WIP
	const arq = await dav('arq1')
	const put = await arq.put(`/remote.php/dav/files/arq1/${WIP_DIR.split('/').map(encodeURIComponent).join('/')}/novo.txt`, { data: 'x' })
	expect(put.status()).toBe(403)
	await arq.dispose()
})
