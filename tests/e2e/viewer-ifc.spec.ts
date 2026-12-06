/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 2.2: abrir um IFC no visualizador, cache de fragments e visibilidade (R-12).
 *
 * Cria a obra `E2E<hex>` com `ele1` e `arq1` (equipes ELE e ARQ), envia um IFC de teste ao WIP da
 * equipe ELE e remove tudo no fim. Os tempos de carga (sem cache e com cache) vão para a saída.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const FIXTURE = 'tests/fixtures/ifc/OBR1-ELE-ZZ-ZZ-M3-E-0001.ifc'
let fileId = 0

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function asUser(user: string): Promise<APIRequestContext> {
	return playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: user, password: devPassword() } })
}

/** Imagem do canvas: muda quando o modelo aparece (a cena vazia é de uma cor só). */
async function snapshot(canvas: Locator): Promise<Buffer> {
	return canvas.screenshot()
}

async function openViewer(page: Page, id: number): Promise<Locator> {
	await page.goto(`/index.php/apps/bimcde/viewer?project=${CODE}&files=${id}`)
	const root = page.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
	return root
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E viewer')
	occ('bimcde:member:add', CODE, 'ele1', 'team_member', '--team=ELE')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	const ele = await asUser('ele1')
	const dir = encodeURI(`/remote.php/dav/files/ele1/CDE/${CODE} – Em andamento – ELE`)
	const res = await ele.put(`${dir}/modelo.ifc`, { data: readFileSync(FIXTURE) })
	expect(res.status()).toBe(201)
	fileId = Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
	expect(fileId).toBeGreaterThan(0)
	await ele.dispose()
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-viewer'], { encoding: 'utf8' })
})

test('primeira abertura converte o IFC e guarda o cache; a segunda usa o cache sem baixar o IFC', async ({ page }) => {
	const problems: string[] = []
	page.on('console', (msg) => {
		// o 404 de /fragments na primeira abertura é o "ainda não há cache" esperado
		const expectedMiss = msg.location().url.includes('/fragments') && /status of 404/.test(msg.text())
		if (!expectedMiss && (msg.type() === 'error' || /content security policy|refused to/i.test(msg.text()))) {
			problems.push(msg.text())
		}
	})
	page.on('pageerror', (err) => problems.push(String(err)))
	await login(page, 'ele1')

	// 1ª abertura: sem cache
	let contentRequests = 0
	page.on('request', (req) => {
		if (req.url().includes(`/files/${fileId}/content`)) {
			contentRequests++
		}
	})
	const root = await openViewer(page, fileId)
	const canvas = root.locator('canvas')
	const empty = await snapshot(canvas)
	await expect(root).toHaveAttribute('data-load-source', 'ifc', { timeout: 60_000 })
	await expect(root).toHaveAttribute('data-models', '1')
	await expect(root).toHaveAttribute('data-cache-saved', 'true', { timeout: 30_000 })
	expect(contentRequests).toBe(1)
	const firstMs = Number(await root.getAttribute('data-load-ms'))
	await expect(root.locator('.bimcde-viewer__status')).toContainText(/Model ready|Modelo pronto/)
	// o modelo aparece: a imagem deixa de ser a cena vazia
	await expect.poll(async () => !(await snapshot(canvas)).equals(empty), { timeout: 15_000 }).toBe(true)

	// 2ª abertura: o cache existe, então o IFC não é baixado
	contentRequests = 0
	const root2 = await openViewer(page, fileId)
	await expect(root2).toHaveAttribute('data-load-source', 'cache', { timeout: 60_000 })
	expect(contentRequests).toBe(0)
	const secondMs = Number(await root2.getAttribute('data-load-ms'))
	await expect.poll(async () => !(await snapshot(root2.locator('canvas'))).equals(empty), { timeout: 15_000 }).toBe(true)

	// o tempo vai para a saída (docs/test-reports/2.2.md): meta de ≤ 30% em IFCs grandes
	console.log(`[2.2] tempo de carga: 1ª abertura ${firstMs} ms, 2ª abertura (cache) ${secondMs} ms (${Math.round(100 * secondMs / firstMs)}%)`)
	expect(problems).toEqual([])
})

test('"recarregar do IFC original" ignora o cache', async ({ page }) => {
	await login(page, 'ele1')
	const root = await openViewer(page, fileId)
	await expect(root).toHaveAttribute('data-load-source', 'cache', { timeout: 60_000 })
	await root.getByRole('button', { name: /Reload from the original IFC|Recarregar do IFC original/ }).click()
	await expect(root).toHaveAttribute('data-load-source', 'ifc', { timeout: 60_000 })
	await expect(root).toHaveAttribute('data-models', '1')
})

test('quem não enxerga o arquivo recebe 404 no conteúdo e nos fragments e vê a mensagem de erro', async ({ page }) => {
	for (const user of ['externo1', 'arq1']) {
		await login(page, user)
		await page.goto('/index.php/apps/bimcde/')
		const token = await page.evaluate(() => document.head.getAttribute('data-requesttoken') ?? '')
		expect(token).not.toBe('')
		for (const what of ['content', 'fragments']) {
			const res = await page.request.get(`/index.php/apps/bimcde/api/v1/files/${fileId}/${what}`, { headers: { requesttoken: token } })
			expect(res.status(), `${user} ${what}`).toBe(404)
		}
		const put = await page.request.put(`/index.php/apps/bimcde/api/v1/files/${fileId}/fragments?etag=abcdef0123456789`, { headers: { requesttoken: token }, data: 'FRAG0123456789012345' })
		expect(put.status(), `${user} PUT`).toBe(404)

		const root = await openViewer(page, fileId)
		await expect(root).toHaveAttribute('data-model-error', /.+/, { timeout: 30_000 })
		await expect(root.locator('.bimcde-viewer__status')).toContainText(/could not be loaded|Não foi possível carregar/)
		await page.context().clearCookies()
	}
})

// Medição com um IFC grande (não roda no CI): BIMCDE_LARGE_IFC=tests/fixtures/large/grande-30k.ifc
// (gerado por dev/tools/gen-large-ifc.py). Meta da etapa 2.2: 2ª abertura ≤ 30% da 1ª.
test('IFC grande: tempos da primeira e da segunda abertura', async ({ page }) => {
	const large = process.env.BIMCDE_LARGE_IFC
	test.skip(!large, 'defina BIMCDE_LARGE_IFC para medir')
	test.setTimeout(600_000)
	const ele = await asUser('ele1')
	const dir = encodeURI(`/remote.php/dav/files/ele1/CDE/${CODE} – Em andamento – ELE`)
	const res = await ele.put(`${dir}/grande.ifc`, { data: readFileSync(large!), timeout: 300_000 })
	expect(res.status()).toBe(201)
	const id = Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
	await ele.dispose()

	await login(page, 'ele1')
	const root = await openViewer(page, id)
	await expect(root).toHaveAttribute('data-load-source', 'ifc', { timeout: 480_000 })
	await expect(root).toHaveAttribute('data-cache-saved', 'true', { timeout: 120_000 })
	const first = Number(await root.getAttribute('data-load-ms'))

	const root2 = await openViewer(page, id)
	await expect(root2).toHaveAttribute('data-load-source', 'cache', { timeout: 240_000 })
	const second = Number(await root2.getAttribute('data-load-ms'))
	const size = readFileSync(large!).length
	console.log(`[2.2] IFC grande (${(size / 1048576).toFixed(1)} MB): 1ª abertura ${first} ms, 2ª abertura (cache) ${second} ms (${Math.round(100 * second / first)}%)`)
	expect(second).toBeLessThanOrEqual(first * 0.3)
})
