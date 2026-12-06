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
 * Etapa 2.4: visualizador de PDF e imagens (páginas, zoom, rotação, miniaturas, busca, camada de
 * marcações e comparação de revisões) e a ausência de violações de CSP (worker do pdf.js).
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const SHOTS = 'docs/test-reports/img'
const ids: Record<string, number> = {}

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function upload(name: string, file: string): Promise<number> {
	const ctx = await playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: 'arq1', password: devPassword() } })
	const dir = encodeURI(`/remote.php/dav/files/arq1/CDE/${CODE} – Em andamento – ARQ`)
	const res = await ctx.put(`${dir}/${name}`, { data: readFileSync(file) })
	expect(res.status()).toBe(201)
	await ctx.dispose()
	return Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
}

/** Erros de console e de CSP; o teste falha se houver algum. */
function watch(page: Page): string[] {
	const problems: string[] = []
	page.on('console', (msg) => {
		if (msg.type() === 'error' || /content security policy|refused to/i.test(msg.text())) {
			problems.push(msg.text())
		}
	})
	page.on('pageerror', (err) => problems.push(String(err)))
	return problems
}

async function openViewer(page: Page, files: number[]): Promise<Locator> {
	await page.goto(`/index.php/apps/bimcde/viewer?project=${CODE}&files=${files.join(',')}`)
	const root = page.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-pdf-state', 'ready', { timeout: 30_000 })
	return root
}

/** Proporção de pixels não brancos de um canvas (0 = página em branco). */
async function inkOf(canvas: Locator): Promise<number> {
	return canvas.evaluate((el: HTMLCanvasElement) => {
		const data = el.getContext('2d')!.getImageData(0, 0, el.width, el.height).data
		let ink = 0
		for (let i = 0; i < data.length; i += 4) {
			if (data[i] < 200 || data[i + 1] < 200 || data[i + 2] < 200) {
				ink++
			}
		}
		return ink / (el.width * el.height)
	})
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E PDF')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	ids.pdf = await upload('prancha.pdf', 'tests/fixtures/pdf/OBR1-ARQ-ZZ-00-DR-A-0001.pdf')
	ids.rev2 = await upload('prancha-rev2.pdf', 'tests/fixtures/pdf/OBR1-ARQ-ZZ-00-DR-A-0001-rev2.pdf')
	ids.png = await upload('planta.png', 'tests/fixtures/img/OBR1-ARQ-ZZ-00-DR-A-0003.png')
	mkdirSync(SHOTS, { recursive: true })
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-pdf'], { encoding: 'utf8' })
})

test('abre o PDF: páginas, desenho, camada de texto e de marcações, sem violação de CSP', async ({ page }) => {
	const problems = watch(page)
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.pdf])
	await expect(root).toHaveAttribute('data-pdf-mode', 'pdf')
	await expect(root).toHaveAttribute('data-pages', '2')
	const first = root.locator('.bimcde-pdf__page[data-page="1"]')
	await expect(first).toHaveAttribute('data-rendered', 'true', { timeout: 20_000 })
	expect(await inkOf(first.locator('canvas'))).toBeGreaterThan(0.001)
	// a camada de texto existe e a de marcações usa o espaço normalizado 0..1
	await expect(first.locator('.bimcde-pdf__text span').first()).toBeAttached()
	await expect(first.locator('svg.bimcde-pdf__overlay')).toHaveAttribute('viewBox', '0 0 1 1')
	await expect(root.locator('.bimcde-pdf__page')).toHaveCount(2)
	expect(problems).toEqual([])
	await page.screenshot({ path: `${SHOTS}/2.4-pdf.png` })
})

test('zoom, ajuste à largura, rotação e navegação entre páginas', async ({ page }) => {
	const problems = watch(page)
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.pdf])
	// o painel de apontamentos entra depois e estreita a área; o ajuste inicial é refeito
	await expect(root).toHaveClass(/bimcde-pdf--with-panel/)
	const fitted = Number(await root.getAttribute('data-zoom'))
	expect(fitted).toBeGreaterThan(0.25)
	await root.locator('[data-tool="pdf-zoom-in"]').click()
	const zoomed = Number(await root.getAttribute('data-zoom'))
	expect(zoomed).toBeGreaterThan(fitted)
	await root.locator('[data-tool="pdf-zoom-out"]').click()
	await root.locator('[data-tool="pdf-zoom-out"]').click()
	expect(Number(await root.getAttribute('data-zoom'))).toBeLessThan(fitted)
	await root.locator('[data-tool="pdf-fit"]').click()
	expect(Number(await root.getAttribute('data-zoom'))).toBeCloseTo(fitted, 1)

	// girar troca largura e altura da página e a vista continua desenhada
	const wrap = root.locator('.bimcde-pdf__page[data-page="1"]')
	const before = (await wrap.boundingBox())!
	await root.locator('[data-tool="pdf-rotate"]').click()
	await expect(root).toHaveAttribute('data-rotation', '90')
	await expect(wrap).toHaveAttribute('data-rendered', 'true', { timeout: 20_000 })
	const after = (await wrap.boundingBox())!
	expect(after.height).toBeGreaterThan(before.height)
	expect(await inkOf(wrap.locator('canvas'))).toBeGreaterThan(0.001)
	await root.locator('[data-tool="pdf-rotate"]').click()
	await root.locator('[data-tool="pdf-rotate"]').click()
	await root.locator('[data-tool="pdf-rotate"]').click()
	await expect(root).toHaveAttribute('data-rotation', '0')

	await root.locator('[data-tool="pdf-next"]').click()
	await expect(root).toHaveAttribute('data-page', '2')
	await root.locator('[data-tool="pdf-prev"]').click()
	await expect(root).toHaveAttribute('data-page', '1')
	await root.locator('[data-tool="pdf-page"]').fill('2')
	await root.locator('[data-tool="pdf-page"]').dispatchEvent('change')
	await expect(root).toHaveAttribute('data-page', '2')

	// miniaturas: abrem, desenham e levam à página
	await root.locator('[data-tool="pdf-thumbs"]').click()
	await expect(root).toHaveAttribute('data-thumbnails', 'on')
	await root.locator('.bimcde-pdf__thumb[data-page="1"]').click()
	await expect(root).toHaveAttribute('data-page', '1')
	await expect.poll(() => inkOf(root.locator('.bimcde-pdf__thumb[data-page="2"] canvas')), { timeout: 20_000 }).toBeGreaterThan(0.001)
	expect(problems).toEqual([])
})

test('a busca acha o texto (sem diferenciar caixa e acentos), vai à página e destaca', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.pdf])
	const search = root.locator('[data-tool="pdf-search"]')
	await search.fill('obra exemplo')
	await search.press('Enter')
	await expect(root).toHaveAttribute('data-search-pages', '2', { timeout: 20_000 })
	await expect(root).toHaveAttribute('data-search-total', '2')

	// "térreo" com acento acha "TERREO" sem acento, só na página 1
	await search.fill('Térreo')
	await search.press('Enter')
	await expect(root).toHaveAttribute('data-search-pages', '1')
	await expect(root).toHaveAttribute('data-page', '1')
	await expect(root.locator('.bimcde-pdf__page[data-page="1"] .bimcde-pdf__hit').first()).toBeAttached({ timeout: 20_000 })

	// "corte" só existe na página 2; os botões de próximo/anterior levam até ela
	await search.fill('corte aa')
	await search.press('Enter')
	await expect(root).toHaveAttribute('data-page', '2')
	await expect(root.locator('.bimcde-pdf__page[data-page="2"] .bimcde-pdf__hit').first()).toBeAttached({ timeout: 20_000 })
	await page.screenshot({ path: `${SHOTS}/2.4-pdf-busca.png` })

	await search.fill('inexistente')
	await search.press('Enter')
	await expect(root).toHaveAttribute('data-search-total', '0')
})

test('abre uma imagem PNG com zoom e rotação', async ({ page }) => {
	const problems = watch(page)
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.png])
	await expect(root).toHaveAttribute('data-pdf-mode', 'image')
	await expect(root).toHaveAttribute('data-image-size', '800x500')
	const img = root.locator('img[data-tool="image"]')
	await expect.poll(() => img.evaluate((el: HTMLImageElement) => el.complete && el.naturalWidth)).toBe(800)
	const fitted = Number(await root.getAttribute('data-zoom'))
	await root.locator('[data-tool="pdf-zoom-in"]').click()
	expect(Number(await root.getAttribute('data-zoom'))).toBeGreaterThan(fitted)
	const wrap = root.locator('.bimcde-pdf__page--image')
	const before = (await wrap.boundingBox())!
	await root.locator('[data-tool="pdf-rotate"]').click()
	await expect(root).toHaveAttribute('data-rotation', '90')
	const after = (await wrap.boundingBox())!
	expect(after.width).toBeCloseTo(before.height, 0)
	expect(after.height).toBeCloseTo(before.width, 0)
	expect(problems).toEqual([])
	await page.screenshot({ path: `${SHOTS}/2.4-imagem.png` })
})

test('compara duas revisões: diferença e sobreposição', async ({ page }) => {
	const problems = watch(page)
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.pdf, ids.rev2])
	const toggle = root.locator('[data-tool="pdf-compare"]')
	await expect(toggle).toBeVisible()
	await toggle.click()
	await expect(root).toHaveAttribute('data-compare', 'on')
	await expect(root).toHaveAttribute('data-compare-rendered', /\d+/, { timeout: 20_000 })
	await expect(root).toHaveAttribute('data-compare-mode', 'difference')
	const canvas = root.locator('canvas.bimcde-pdf__compare-canvas')
	// diferença: onde as revisões são iguais o canvas fica preto (o filtro de CSS inverte para branco)
	const blackShare = await canvas.evaluate((el: HTMLCanvasElement) => {
		const data = el.getContext('2d')!.getImageData(0, 0, el.width, el.height).data
		let dark = 0
		for (let i = 0; i < data.length; i += 4) {
			if (data[i] < 60 && data[i + 1] < 60 && data[i + 2] < 60) {
				dark++
			}
		}
		return dark / (el.width * el.height)
	})
	expect(blackShare).toBeGreaterThan(0.8)
	// e há diferenças (a parede mudou de lugar)
	expect(await canvas.evaluate((el: HTMLCanvasElement) => {
		const data = el.getContext('2d')!.getImageData(0, 0, el.width, el.height).data
		for (let i = 0; i < data.length; i += 4) {
			if (data[i] > 200) {
				return true
			}
		}
		return false
	})).toBe(true)
	await page.screenshot({ path: `${SHOTS}/2.4-comparacao.png` })

	await root.locator('[data-tool="pdf-compare-overlay"]').click()
	await expect(root).toHaveAttribute('data-compare-mode', 'overlay')
	await toggle.click()
	await expect(root).toHaveAttribute('data-compare', 'off')
	expect(problems).toEqual([])
})
