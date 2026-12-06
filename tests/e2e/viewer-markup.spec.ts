/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Locator, Page } from '@playwright/test'

import { expect, request as playwrightRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdirSync, readFileSync } from 'node:fs'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 3.5: marcações sobre PDF. `arq1` marca a página 2 (retângulo, nuvem, seta, pino e nota) com
 * a vista girada, cria um apontamento, e a marcação volta na mesma posição ao reabrir pela miniatura
 * e pelo link da tela de apontamentos.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const SHOTS = process.env.BIMCDE_SHOTS ?? 'docs/test-reports/img'
const ids: Record<string, number> = {}

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function api(page: Page, path: string): Promise<unknown> {
	const token = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
	const res = await page.request.get(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}${path}`, { headers: { requesttoken: token } })
	expect(res.status()).toBe(200)
	return res.json()
}

/** Arrasta o mouse entre dois pontos da página, dados em fração da página como exibida. */
async function drag(page: Page, wrap: Locator, from: [number, number], to: [number, number]): Promise<void> {
	const box = (await wrap.boundingBox())!
	await page.mouse.move(box.x + box.width * from[0], box.y + box.height * from[1])
	await page.mouse.down()
	await page.mouse.move(box.x + box.width * to[0], box.y + box.height * to[1], { steps: 6 })
	await page.mouse.up()
}

async function tap(page: Page, wrap: Locator, at: [number, number]): Promise<void> {
	const box = (await wrap.boundingBox())!
	await page.mouse.click(box.x + box.width * at[0], box.y + box.height * at[1])
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E marcacoes')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	const ctx = await playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: 'arq1', password: devPassword() } })
	const dir = encodeURI(`/remote.php/dav/files/arq1/CDE/${CODE} – Em andamento – ARQ`)
	const res = await ctx.put(`${dir}/prancha.pdf`, { data: readFileSync('tests/fixtures/pdf/OBR1-ARQ-ZZ-00-DR-A-0001.pdf') })
	expect(res.status()).toBe(201)
	ids.pdf = Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
	await ctx.dispose()
	mkdirSync(SHOTS, { recursive: true })
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-markup'], { encoding: 'utf8' })
})

test('marca a página 2 com a vista girada, cria o apontamento e reabre a marcação no mesmo lugar', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto(`/index.php/apps/bimcde/viewer?project=${CODE}&files=${ids.pdf}`)
	const root = page.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-pdf-state', 'ready', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-pages', '2')
	// o painel de apontamentos só aparece em arquivos de uma obra
	await expect(page.locator('[data-panel="issues"]')).toBeVisible({ timeout: 15_000 })

	// vista girada 90°: as marcações têm de ser gravadas no espaço sem rotação
	await page.locator('[data-tool="pdf-rotate"]').click()
	await expect(root).toHaveAttribute('data-rotation', '90')
	await page.locator('[data-tool="pdf-page"]').fill('2')
	await page.locator('[data-tool="pdf-page"]').dispatchEvent('change')
	const wrap = root.locator('.bimcde-pdf__page[data-page="2"]')
	await expect(wrap).toHaveAttribute('data-rendered', 'true', { timeout: 20_000 })
	// a página inteira precisa caber na tela: os pontos marcados são frações da página
	const scroller = root.locator('.bimcde-pdf__scroller')
	for (let i = 0; i < 8 && (await wrap.boundingBox())!.height > (await scroller.boundingBox())!.height - 24; i++) {
		await page.locator('[data-tool="pdf-zoom-out"]').click()
		await page.waitForTimeout(200)
	}
	await page.locator('[data-tool="pdf-page"]').fill('2')
	await page.locator('[data-tool="pdf-page"]').dispatchEvent('change')
	await expect(wrap).toHaveAttribute('data-rendered', 'true', { timeout: 20_000 })
	await wrap.scrollIntoViewIfNeeded()
	const fit = await wrap.boundingBox()
	const area = await scroller.boundingBox()
	expect(fit!.y + fit!.height).toBeLessThanOrEqual(area!.y + area!.height + 1)
	expect(fit!.y).toBeGreaterThanOrEqual(area!.y - 1)

	// sem texto, a nota não é gravada
	await page.locator('[data-tool="markup-note-text"]').fill('')
	await page.locator('[data-tool="markup-text"]').click()
	await tap(page, wrap, [0.9, 0.9])
	await expect(root).toHaveAttribute('data-markup-count', '0')
	await page.locator('[data-tool="markup-text"]').click() // desliga
	await page.locator('[data-tool="markup-note-text"]').fill('Ver cota')

	await page.locator('[data-tool="markup-rect"]').click()
	await drag(page, wrap, [0.2, 0.2], [0.5, 0.4])
	await expect(root).toHaveAttribute('data-markup-count', '1')
	await expect(root).toHaveAttribute('data-markup-page', '2')
	await page.locator('[data-tool="markup-cloud"]').click()
	await drag(page, wrap, [0.55, 0.2], [0.8, 0.4])
	await page.locator('[data-tool="markup-arrow"]').click()
	await drag(page, wrap, [0.3, 0.7], [0.5, 0.5])
	await page.locator('[data-tool="markup-pin"]').click()
	await tap(page, wrap, [0.7, 0.7])
	await page.locator('[data-tool="markup-text"]').click()
	await tap(page, wrap, [0.2, 0.8])
	await expect(root).toHaveAttribute('data-markup-count', '5')
	// os cinco desenhos estão na camada da página
	await expect(wrap.locator('.bimcde-pdf__overlay-layer > *')).toHaveCount(5)
	await page.screenshot({ path: `${SHOTS}/3.5-marcacao.png` })

	// desfazer tira a última; refazer a nota
	await page.locator('[data-tool="markup-undo"]').click()
	await expect(root).toHaveAttribute('data-markup-count', '4')
	// a ferramenta continua ligada depois de desfazer
	await expect(root).toHaveAttribute('data-markup-tool', 'text')
	await tap(page, wrap, [0.2, 0.8])
	await expect(root).toHaveAttribute('data-markup-count', '5')

	await page.locator('[data-field="issue-title"]').fill('Cota faltando na prancha')
	await page.locator('[data-tool="issue-create"]').click()
	await expect(page.locator('[data-role="issue-message"]')).toContainText('created')

	const topics = await api(page, '/topics') as Array<{ guid: string, title: string }>
	const topic = topics.find((x) => x.title === 'Cota faltando na prancha')!
	const detail = await api(page, `/topics/${topic.guid}`) as { document_references: Array<{ file_id: number }> }
	expect(detail.document_references.map((r) => r.file_id)).toEqual([ids.pdf])
	const vps = await api(page, `/topics/${topic.guid}/viewpoints`) as Array<Record<string, any>>
	expect(vps).toHaveLength(1)
	const vp = vps[0]
	expect(vp.kind).toBe('pdf')
	expect(vp.pdf_markup.file_id).toBe(ids.pdf)
	expect(vp.pdf_markup.page).toBe(2)
	expect(vp.pdf_markup.shapes.map((s: { type: string }) => s.type)).toEqual(['rect', 'cloud', 'arrow', 'pin', 'text'])
	expect(vp.pdf_markup.shapes[4].text).toBe('Ver cota')
	// retângulo desenhado na vista girada 90° de (0.2,0.2) a (0.5,0.4): no espaço sem rotação x=v, y=1-u
	const rect = vp.pdf_markup.shapes[0].points
	expect(rect[0].x).toBeCloseTo(0.2, 1)
	expect(rect[0].y).toBeCloseTo(0.8, 1)
	expect(rect[1].x).toBeCloseTo(0.4, 1)
	expect(rect[1].y).toBeCloseTo(0.5, 1)
	for (const s of vp.pdf_markup.shapes) {
		for (const p of s.points) {
			expect(p.x).toBeGreaterThanOrEqual(0)
			expect(p.x).toBeLessThanOrEqual(1)
			expect(p.y).toBeGreaterThanOrEqual(0)
			expect(p.y).toBeLessThanOrEqual(1)
		}
	}
	const r = vp.pdf_markup.rect
	expect(r.w).toBeGreaterThan(0.2)
	expect(r.x + r.w).toBeLessThanOrEqual(1.0000001)
	// a imagem da região vem com a marcação desenhada
	const img = await page.request.get(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}/topics/${topic.guid}/viewpoints/${vp.guid}/snapshot`)
	expect(img.status()).toBe(200)
	expect((await img.body()).length).toBeGreaterThan(3000)
	await page.screenshot({ path: `${SHOTS}/3.5-painel.png` })

	// limpa tudo, volta a vista ao normal e reabre pela miniatura: a marcação reaparece
	await page.locator('[data-tool="markup-clear"]').click()
	await expect(root).toHaveAttribute('data-markup-count', '0')
	await expect(wrap.locator('.bimcde-pdf__overlay-layer > *')).toHaveCount(0)
	await page.locator('[data-tool="pdf-rotate"]').click()
	await page.locator('[data-tool="pdf-rotate"]').click()
	await page.locator('[data-tool="pdf-rotate"]').click()
	await expect(root).toHaveAttribute('data-rotation', '0')
	await page.locator('[data-tool="pdf-page"]').fill('1')
	await page.locator('[data-tool="pdf-page"]').dispatchEvent('change')
	await page.locator(`[data-viewpoint="${vp.guid}"]`).click()
	await expect(root).toHaveAttribute('data-markup-opened', '2:5')
	await expect(root).toHaveAttribute('data-page', '2')
	await expect(wrap.locator('.bimcde-pdf__overlay-layer > *')).toHaveCount(5)
	// no vista sem rotação o retângulo está onde foi gravado (x = 0.2..0.4, y = 0.5..0.8)
	const layerBox = (await wrap.boundingBox())!
	const shown = (await wrap.locator('.bimcde-pdf__overlay-layer > rect').first().boundingBox())!
	expect((shown.x - layerBox.x) / layerBox.width).toBeCloseTo(0.2, 1)
	expect((shown.y - layerBox.y) / layerBox.height).toBeCloseTo(0.5, 1)
	await page.screenshot({ path: `${SHOTS}/3.5-reaberto.png` })
})

test('o link da tela de apontamentos abre o PDF na página marcada', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto('/index.php/apps/bimcde/')
	await page.getByText(CODE).first().click()
	await page.getByRole('link', { name: 'Issues', exact: true }).click()
	await page.getByRole('link', { name: 'Cota faltando na prancha' }).click()
	const link = page.locator('[data-cy="viewpoint"]').first()
	await expect(link).toHaveAttribute('href', /apps\/bimcde\/viewer\?.*files=\d+.*issue=.*viewpoint=/)
	const popup = page.waitForEvent('popup', { timeout: 3000 }).catch(() => null)
	await link.click()
	const target = (await popup) ?? page
	const root = target.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-markup-opened', '2:5', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-page', '2')
})
