/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { APIRequestContext, Locator, Page } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync } from 'node:fs'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 3.4: pontos de vista 3D. `arq1` seleciona um elemento, oculta outro, move a câmera e cria
 * um apontamento a partir da vista; depois a vista é perdida e reaberta pela miniatura, pelo painel
 * e pelo link da tela de apontamentos, e a câmera e a seleção voltam.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const ARQ = 'tests/fixtures/ifc/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc'
const SHOTS = process.env.BIMCDE_SHOTS ?? 'docs/test-reports/img'
const ids: Record<string, number> = {}

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function asUser(user: string): Promise<APIRequestContext> {
	return playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: user, password: devPassword() } })
}

async function openViewer(page: Page, query: string, models: number): Promise<Locator> {
	await page.goto(`/index.php/apps/bimcde/viewer?${query}`)
	const root = page.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-models', String(models), { timeout: 60_000 })
	return root
}

async function clickUntil(page: Page, done: () => Promise<boolean>): Promise<void> {
	const box = (await page.locator('#bimcde-viewer canvas').boundingBox())!
	for (let row = 1; row < 9; row++) {
		for (let col = 1; col < 9; col++) {
			await page.mouse.click(box.x + (box.width * col) / 9, box.y + (box.height * row) / 9)
			await page.waitForTimeout(250)
			if (await done()) {
				return
			}
		}
	}
	throw new Error('Nenhum ponto da grade acertou o modelo')
}

/** GET da API interna com a sessão e o token CSRF da própria página. */
async function api(page: Page, path: string): Promise<unknown> {
	const token = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
	const res = await page.request.get(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}${path}`, { headers: { requesttoken: token } })
	expect(res.status()).toBe(200)
	return res.json()
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E pontos de vista')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	const ctx = await asUser('arq1')
	const dir = encodeURI(`/remote.php/dav/files/arq1/CDE/${CODE} – Em andamento – ARQ`)
	const res = await ctx.put(`${dir}/arquitetura.ifc`, { data: readFileSync(ARQ) })
	expect(res.status()).toBe(201)
	ids.arq = Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
	await ctx.dispose()
	mkdirSync(SHOTS, { recursive: true })
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-vp'], { encoding: 'utf8' })
})

test('cria um apontamento a partir da vista e reabre o ponto de vista', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, `project=${CODE}&files=${ids.arq}`, 1)
	// câmera diferente da padrão: vista de topo e depois um giro com o mouse
	await page.locator('[data-tool="view"]').selectOption('top')
	await page.waitForTimeout(1200)
	const box = (await page.locator('#bimcde-viewer canvas').boundingBox())!
	await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2)
	await page.mouse.down()
	await page.mouse.move(box.x + box.width / 2 + 90, box.y + box.height / 2 + 40, { steps: 8 })
	await page.mouse.up()
	await page.waitForTimeout(800)
	await clickUntil(page, async () => (await root.getAttribute('data-selected')) === '1')
	const guid = await root.getAttribute('data-selected-guid')
	expect(guid).toMatch(/^[0-9A-Za-z_$]{22}$/)
	// um corte horizontal, para a vista levar também um plano
	await page.locator('[data-tab="sections"]').click()
	await page.locator('[data-tool="section-add-y"]').click()
	await expect(root).toHaveAttribute('data-clip-planes', '1')

	await page.locator('[data-tab="issues"]').click()
	await page.locator('[data-field="issue-title"]').fill('Interferência na laje')
	await page.locator('[data-tool="issue-create"]').click()
	await expect(page.locator('[data-role="issue-message"]')).toContainText('created')
	const cameraSaved = await root.getAttribute('data-camera-captured')
	expect(cameraSaved).not.toBeNull()
	await page.screenshot({ path: `${SHOTS}/3.4-painel.png` })

	// o servidor guardou câmera BCF (Z para cima), a seleção por IfcGuid, o corte e uma imagem
	const topics = await api(page, '/topics') as Array<{ guid: string, title: string, files: Array<{ file_id: number }> }>
	const topic = topics.find((x) => x.title === 'Interferência na laje')!
	// a lista não traz os arquivos: o detalhe mostra que o apontamento ficou ligado ao modelo aberto
	const detail = await api(page, `/topics/${topic.guid}`) as { files: Array<{ file_id: number }> }
	expect(detail.files.map((f) => f.file_id)).toEqual([ids.arq])
	const vps = await api(page, `/topics/${topic.guid}/viewpoints`) as Array<Record<string, any>>
	expect(vps).toHaveLength(1)
	const vp = vps[0]
	expect(vp.kind).toBe('3d')
	const camera = vp.perspective_camera ?? vp.orthogonal_camera
	expect(Math.hypot(camera.camera_direction.x, camera.camera_direction.y, camera.camera_direction.z)).toBeCloseTo(1, 3)
	expect(vp.components.selection).toEqual([{ ifc_guid: guid }])
	expect(vp.clipping_planes).toHaveLength(1)
	// o plano Y do mundo é o Z da BCF
	expect(Math.abs(vp.clipping_planes[0].direction.z)).toBeCloseTo(1, 3)
	expect(vp.snapshot.snapshot_type).toBe('png')
	// a imagem é pedida por <img>, sem token CSRF: precisa abrir só com a sessão
	const img = await page.request.get(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}/topics/${topic.guid}/viewpoints/${vp.guid}/snapshot`)
	expect(img.status()).toBe(200)
	expect((await img.body()).length).toBeGreaterThan(2000)

	// muda tudo (outra vista, sem seleção, sem corte) e reabre pela miniatura
	await page.locator('[data-tab="sections"]').click()
	await page.locator('[data-tool="section-clear"]').click()
	await page.locator('[data-tool="view"]').selectOption('front')
	await page.waitForTimeout(1200)
	await page.mouse.click(box.x + 6, box.y + box.height / 2)
	await expect(root).toHaveAttribute('data-selected', '0')
	await page.locator('[data-tab="issues"]').click()
	await page.locator(`[data-viewpoint="${vp.guid}"]`).click()
	await expect(root).toHaveAttribute('data-camera-opened', /.+/, { timeout: 15_000 })
	await expect(root).toHaveAttribute('data-selected', '1')
	await expect(root).toHaveAttribute('data-selected-guid', guid!)
	await expect(root).toHaveAttribute('data-clip-planes', '1')
	const before = JSON.parse(cameraSaved!)
	const after = JSON.parse((await root.getAttribute('data-camera-opened'))!)
	expect(after.k).toBe(before.k)
	for (const key of ['p', 'd', 'u'] as const) {
		for (let i = 0; i < 3; i++) {
			expect(Math.abs(after[key][i] - before[key][i])).toBeLessThan(0.02)
		}
	}
	await page.screenshot({ path: `${SHOTS}/3.4-reaberto.png` })
})

test('o link da tela de apontamentos abre o visualizador na vista gravada', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto('/index.php/apps/bimcde/')
	await page.getByText(CODE).first().click()
	await page.getByRole('link', { name: 'Issues', exact: true }).click()
	await page.getByRole('link', { name: 'Interferência na laje' }).click()
	const link = page.locator('[data-cy="viewpoint"]').first()
	await expect(link).toHaveAttribute('href', /apps\/bimcde\/viewer\?.*issue=.*viewpoint=/)
	const popup = page.waitForEvent('popup', { timeout: 3000 }).catch(() => null)
	await link.click()
	const target = (await popup) ?? page
	const root = target.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-viewpoint-opened', /.+/, { timeout: 60_000 })
	await expect(root).toHaveAttribute('data-selected', '1')
	await expect(root).toHaveAttribute('data-clip-planes', '1')
})
