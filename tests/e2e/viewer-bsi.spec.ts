/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { existsSync, readdirSync, readFileSync } from 'node:fs'
import { devPassword, login } from './helpers.ts'

/**
 * IFCs reais da buildingSMART (Sample-Test-Files, CC BY 4.0): conversão e carga no visualizador nos três
 * esquemas, federação de três disciplinas e ida e volta de um ponto de vista 3D.
 *
 * Os arquivos não estão no repositório: `dev/tools/fetch-bsi-samples.sh` os baixa para
 * `tests/fixtures/large/buildingsmart/`. Sem eles, a suíte é pulada. Resultado em docs/test-reports/ifc-reais.md.
 */
const DIR = 'tests/fixtures/large/buildingsmart'
const HAVE = existsSync(DIR)
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const ids = new Map<string, number>()

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function asUser(user: string): Promise<APIRequestContext> {
	return playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: user, password: devPassword() } })
}

/** Caminhos relativos a DIR, p. ex. `ifc4/simple-scene/Building-Architecture.ifc`. */
function samples(): string[] {
	if (!HAVE) {
		return []
	}
	const out: string[] = []
	for (const schema of readdirSync(DIR)) {
		for (const set of readdirSync(`${DIR}/${schema}`)) {
			for (const f of readdirSync(`${DIR}/${schema}/${set}`)) {
				if (f.endsWith('.ifc')) {
					out.push(`${schema}/${set}/${f}`)
				}
			}
		}
	}
	return out.sort()
}

const flat = (rel: string): string => rel.replace(/\//g, '__')

function watchProblems(page: Page): string[] {
	const problems: string[] = []
	page.on('console', (msg) => {
		const expectedMiss = msg.location().url.includes('/fragments') && /status of 404/.test(msg.text())
		if (!expectedMiss && (msg.type() === 'error' || /content security policy|refused to/i.test(msg.text()))) {
			problems.push(msg.text())
		}
	})
	page.on('pageerror', (err) => problems.push(String(err)))
	return problems
}

async function openViewer(page: Page, files: number[], timeout = 90_000): Promise<Locator> {
	await page.goto(`/index.php/apps/bimcde/viewer?project=${CODE}&files=${files.join(',')}`)
	const root = page.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-models', String(files.length), { timeout })
	return root
}

async function clickUntil(page: Page, done: () => Promise<boolean>): Promise<void> {
	const box = (await page.locator('#bimcde-viewer canvas').boundingBox())!
	for (let row = 1; row < 12; row++) {
		for (let col = 1; col < 12; col++) {
			await page.mouse.click(box.x + (box.width * col) / 12, box.y + (box.height * row) / 12)
			await page.waitForTimeout(200)
			if (await done()) {
				return
			}
		}
	}
	throw new Error('Nenhum ponto da grade acertou o modelo')
}

async function api(page: Page, path: string): Promise<unknown> {
	const token = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
	const res = await page.request.get(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}${path}`, { headers: { requesttoken: token } })
	expect(res.status()).toBe(200)
	return res.json()
}

test.describe.configure({ mode: 'serial' })
test.skip(!HAVE, 'sem os IFCs da buildingSMART: rode dev/tools/fetch-bsi-samples.sh')
test.setTimeout(180_000)

test.beforeAll(async () => {
	if (!HAVE) {
		return
	}
	occ('bimcde:project:create', CODE, 'Obra de teste E2E IFCs reais')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	const ctx = await asUser('arq1')
	const dir = encodeURI(`/remote.php/dav/files/arq1/CDE/${CODE} – Em andamento – ARQ`)
	for (const rel of samples()) {
		const res = await ctx.put(`${dir}/${flat(rel)}`, { data: readFileSync(`${DIR}/${rel}`) })
		expect(res.status(), rel).toBe(201)
		ids.set(rel, Number(res.headers()['oc-fileid']?.replace(/\D.*$/, '')))
	}
	await ctx.dispose()
})

test.afterAll(() => {
	if (HAVE) {
		execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-bsi'], { encoding: 'utf8' })
	}
})

for (const rel of samples()) {
	test(`carrega ${rel}`, async ({ page }) => {
		const problems = watchProblems(page)
		await login(page, 'arq1')
		const root = await openViewer(page, [ids.get(rel)!])
		await expect(root).toHaveAttribute('data-load-source', 'ifc', { timeout: 60_000 })
		const first = Number(await root.getAttribute('data-load-ms'))
		const empty = await page.locator('#bimcde-viewer canvas').screenshot()
		// o modelo aparece: o canvas deixa de ser a cena vazia
		const drawn = await expect.poll(async () => !(await page.locator('#bimcde-viewer canvas').screenshot()).equals(empty), { timeout: 15_000 }).toBe(true).then(() => true, () => false)
		await expect(root).toHaveAttribute('data-cache-saved', 'true', { timeout: 30_000 })
		const size = readFileSync(`${DIR}/${rel}`).length
		// 2ª abertura: do cache
		const again = await openViewer(page, [ids.get(rel)!])
		await expect(again).toHaveAttribute('data-load-source', 'cache', { timeout: 60_000 })
		const second = Number(await again.getAttribute('data-load-ms'))
		console.log(`[ifc-reais] ${rel}\t${size}\t${first}\t${second}\t${drawn ? 'desenhou' : 'CENA VAZIA'}`)
		expect(drawn, 'o modelo aparece no canvas').toBe(true)
		expect(problems).toEqual([])
	})
}

test('federa Arquitetura, Estrutura e Hvac (IFC4) e tudo continua visível', async ({ page }) => {
	const problems = watchProblems(page)
	await login(page, 'arq1')
	const files = ['Architecture', 'Structural', 'Hvac'].map((d) => ids.get(`ifc4/simple-scene/Building-${d}.ifc`)!)
	const root = await openViewer(page, files, 120_000)
	await expect(root.locator('.bimcde-viewer__status')).toContainText(/Model ready|Modelo pronto/)
	await page.locator('[data-tab="tree"]').click()
	await expect(page.locator('[data-model]')).toHaveCount(3)
	expect(problems).toEqual([])
})

test('ponto de vista 3D: câmera e seleção voltam depois de reabrir', async ({ page }) => {
	await login(page, 'arq1')
	const arq = ids.get('ifc4/simple-scene/Building-Architecture.ifc')!
	const root = await openViewer(page, [arq])
	await page.locator('[data-tool="view"]').selectOption('top')
	await page.waitForTimeout(1200)
	await clickUntil(page, async () => (await root.getAttribute('data-selected')) === '1')
	const guid = await root.getAttribute('data-selected-guid')
	expect(guid).toMatch(/^[0-9A-Za-z_$]{22}$/)
	await page.locator('[data-tab="issues"]').click()
	await page.locator('[data-field="issue-title"]').fill('Apontamento no IFC real')
	await page.locator('[data-tool="issue-create"]').click()
	await expect(page.locator('[data-role="issue-message"]')).toContainText('created')
	const saved = JSON.parse((await root.getAttribute('data-camera-captured'))!)

	const topics = await api(page, '/topics') as Array<{ guid: string, title: string }>
	const topic = topics.find((x) => x.title === 'Apontamento no IFC real')!
	const vps = await api(page, `/topics/${topic.guid}/viewpoints`) as Array<Record<string, any>>
	expect(vps[0].components.selection).toEqual([{ ifc_guid: guid }])

	// reabre a página inteira e o ponto de vista pelo link do apontamento
	await page.goto(`/index.php/apps/bimcde/viewer?project=${CODE}&files=${arq}&issue=${topic.guid}&viewpoint=${vps[0].guid}`)
	const root2 = page.locator('#bimcde-viewer')
	await expect(root2).toHaveAttribute('data-viewpoint-opened', /.+/, { timeout: 90_000 })
	await expect(root2).toHaveAttribute('data-selected', '1')
	await expect(root2).toHaveAttribute('data-selected-guid', guid!)
	const after = JSON.parse((await root2.getAttribute('data-camera-opened') ?? await root2.getAttribute('data-viewpoint-opened'))!)
	if (after.p) {
		for (const key of ['p', 'd', 'u'] as const) {
			for (let i = 0; i < 3; i++) {
				expect(Math.abs(after[key][i] - saved[key][i])).toBeLessThan(0.02)
			}
		}
	}
})
