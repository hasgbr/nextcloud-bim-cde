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
 * Etapa 5.7: checklist de revisão pela interface. O administrador aceita só IFC4 e torna um critério
 * obrigatório; um IFC2X3 enviado fica bloqueado para o líder; com o esquema aceito e o critério confirmado,
 * a aprovação passa e o resultado fica no pedido.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const WIP_DIR = `CDE/${CODE} – Em andamento – ARQ`
const NAME = `${CODE}-ARQ-ZZ-ZZ-M3-A-0001.ifc`
const SHOTS = process.env.BIMCDE_SHOTS ?? ''
let projectId = ''

const IFC = (schema: string): string => `ISO-10303-21;\nHEADER;\nFILE_DESCRIPTION(('ViewDefinition [CoordinationView]'),'2;1');\nFILE_NAME('m.ifc','2026-01-01T00:00:00',(''),(''),'','Sistema Exemplo','');\nFILE_SCHEMA(('${schema}'));\nENDSEC;\nDATA;\nENDSEC;\nEND-ISO-10303-21;\n`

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
	occ('bimcde:project:create', CODE, 'Obra de teste E2E checklist')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'arq_lider', 'team_lead', '--team=ARQ')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
	const arq = await dav('arq1')
	const put = await arq.put(`/remote.php/dav/files/arq1/${WIP_DIR.split('/').map(encodeURIComponent).join('/')}/${encodeURIComponent(NAME)}`, { data: IFC('IFC2X3') })
	expect(put.status()).toBeLessThan(300)
	await arq.dispose()
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-criadores'], { encoding: 'utf8' })
})

test('o administrador aceita só IFC4 e torna um critério obrigatório', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/reviews`)
	await expect(page.locator('[data-cy="checklist-row"]')).toHaveCount(6)
	await page.locator('[data-cy="schema-IFC4"]').check({ force: true })
	await page.locator('[data-cy="checklist-row"]').first().locator('input[type="checkbox"]').nth(1).check({ force: true })
	await page.locator('[data-cy="checklist-save"]').click()
	await page.reload()
	await expect(page.locator('[data-cy="schema-IFC4"]')).toBeChecked()
	await expect(page.locator('[data-cy="checklist-row"]').first().locator('input[type="checkbox"]').nth(1)).toBeChecked()
	if (SHOTS !== '') {
		await page.locator('[data-cy="checklist-settings"]').screenshot({ path: `${SHOTS}/5.7-checklist-settings.png` })
	}
})

test('um IFC2X3 enviado fica bloqueado para o líder', async ({ page }) => {
	const arq = await dav('arq1')
	const prop = await arq.fetch(`/remote.php/dav/files/arq1/${WIP_DIR.split('/').map(encodeURIComponent).join('/')}/${encodeURIComponent(NAME)}`, {
		method: 'PROPFIND',
		data: '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
	})
	const fileId = Number(/<oc:fileid>(\d+)<\/oc:fileid>/.exec(await prop.text())?.[1])
	await arq.dispose()
	await login(page, 'arq1')
	const sent = await appApi(page, 'POST', '/reviews', { fileId, suitability_code: 'coordination', title: 'Modelo arquitetônico' })
	expect(sent.status).toBe(201)

	await page.context().clearCookies()
	await login(page, 'arq_lider')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/reviews`)
	await page.locator('[data-cy="review-approve"]').click()
	await expect(page.locator('[data-cy="review-blocker"]')).toContainText('IFC2X3')
	await expect(page.locator('[data-cy="auto-checks"]')).toContainText(/IFC2X3/)
	await expect(page.locator('[data-cy="review-confirm"]')).toBeDisabled()
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.7-approval-blocked.png` })
	}
})

test('com o esquema aceito e o critério confirmado, a aprovação passa', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/reviews`)
	await page.locator('[data-cy="schema-IFC2X3"]').check({ force: true })
	await page.locator('[data-cy="checklist-save"]').click()
	await page.reload()
	await expect(page.locator('[data-cy="schema-IFC2X3"]')).toBeChecked()

	await page.context().clearCookies()
	await login(page, 'arq_lider')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/reviews`)
	await page.locator('[data-cy="review-approve"]').click()
	await expect(page.locator('[data-cy="review-blocker"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="review-confirm"]')).toBeDisabled() // falta o critério obrigatório
	await page.locator('[data-cy="criterion-cde_metadata"]').check({ force: true })
	await expect(page.locator('[data-cy="review-confirm"]')).toBeEnabled()
	// o diálogo entra com uma transição de opacidade: medir o contraste no meio dela dá cinza sobre cinza
	await page.waitForFunction(() => {
		const el = document.querySelector('.dialog__name')
		if (!el) {
			return false
		}
		let opacity = 1
		for (let n: Element | null = el; n; n = n.parentElement) {
			opacity *= Number(getComputedStyle(n).opacity)
		}
		return opacity > 0.99
	})
	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')).toEqual([])
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/5.7-approval-checklist.png` })
	}
	await page.locator('[data-cy="review-confirm"]').click()
	await expect(page.locator('[data-cy="review-row"]')).toHaveCount(0)
})
