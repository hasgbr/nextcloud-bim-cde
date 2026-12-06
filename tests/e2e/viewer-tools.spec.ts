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
 * Etapa 2.3: ferramentas do visualizador 3D (propriedades, árvore, visibilidade, cortes, medições,
 * vistas e federação). Os ganchos são atributos `data-*` do contêiner e dos botões.
 *
 * Obra `E2E<hex>`: `arq1` tem dois modelos no WIP da equipe ARQ; `ele1` tem outro no WIP da ELE,
 * que `arq1` não pode ver (nem na lista de federação).
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const BASE = process.env.NC_URL ?? 'http://localhost:8080'
const ARQ = 'tests/fixtures/ifc/OBR1-ARQ-ZZ-ZZ-M3-A-0001.ifc'
const ELE = 'tests/fixtures/ifc/OBR1-ELE-ZZ-ZZ-M3-E-0001.ifc'
const SHOTS = 'docs/test-reports/img'
const ids: Record<string, number> = {}

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function asUser(user: string): Promise<APIRequestContext> {
	return playwrightRequest.newContext({ baseURL: BASE, httpCredentials: { username: user, password: devPassword() } })
}

async function upload(user: string, team: string, name: string, file: string): Promise<number> {
	const ctx = await asUser(user)
	const dir = encodeURI(`/remote.php/dav/files/${user}/CDE/${CODE} – Em andamento – ${team}`)
	const res = await ctx.put(`${dir}/${name}`, { data: readFileSync(file) })
	expect(res.status()).toBe(201)
	await ctx.dispose()
	return Number(res.headers()['oc-fileid']?.replace(/\D.*$/, ''))
}

async function openViewer(page: Page, files: number[]): Promise<Locator> {
	await page.goto(`/index.php/apps/bimcde/viewer?project=${CODE}&files=${files.join(',')}`)
	const root = page.locator('#bimcde-viewer')
	await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
	await expect(root).toHaveAttribute('data-models', String(files.length), { timeout: 60_000 })
	return root
}

/**
 * Clica em pontos de uma grade sobre o canvas até a condição valer (acertar um elemento depende
 * de onde o modelo ficou na tela).
 */
async function clickUntil(page: Page, done: () => Promise<boolean>, clicks = 1): Promise<void> {
	const box = (await page.locator('#bimcde-viewer canvas').boundingBox())!
	const found: Array<[number, number]> = []
	for (let row = 1; row < 9; row++) {
		for (let col = 1; col < 9; col++) {
			const x = box.x + (box.width * col) / 9
			const y = box.y + (box.height * row) / 9
			await page.mouse.click(x, y)
			await page.waitForTimeout(250)
			if (await done()) {
				found.push([x, y])
				if (found.length >= clicks) {
					return
				}
			}
		}
	}
	throw new Error('Nenhum ponto da grade acertou o modelo')
}

const attr = (root: Locator, name: string): Promise<string | null> => root.getAttribute(name)

test.describe.configure({ mode: 'serial' })

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E ferramentas')
	occ('bimcde:member:add', CODE, 'ele1', 'team_member', '--team=ELE')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	ids.arq = await upload('arq1', 'ARQ', 'arquitetura.ifc', ARQ)
	ids.arq2 = await upload('arq1', 'ARQ', 'segundo.ifc', ELE)
	ids.ele = await upload('ele1', 'ELE', 'eletrica.ifc', ELE)
	mkdirSync(SHOTS, { recursive: true })
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-tools'], { encoding: 'utf8' })
})

test('clicar num elemento mostra GlobalId, categoria e Psets no painel', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.arq])
	await clickUntil(page, async () => (await attr(root, 'data-selected')) === '1')
	const panel = page.locator('[data-panel="properties"]')
	await expect(panel).toBeVisible()
	// GlobalId do IFC tem 22 caracteres
	await expect(panel.locator('[data-field="guid"]')).toHaveText(/^[0-9A-Za-z_$]{22}$/)
	await expect(root).toHaveAttribute('data-selected-guid', /^[0-9A-Za-z_$]{22}$/)
	await expect(panel.locator('[data-field="name"]')).not.toHaveText('')
	await page.screenshot({ path: `${SHOTS}/2.3-propriedades.png` })
	// clicar no vazio (canto do canvas) limpa a seleção
	const box = (await page.locator('#bimcde-viewer canvas').boundingBox())!
	await page.mouse.click(box.x + 6, box.y + box.height / 2)
	await expect(root).toHaveAttribute('data-selected', '0')
	await expect(panel).toContainText('Click an element')
})

test('árvore espacial: ramos, seleção, ocultar, isolar e mostrar tudo', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.arq])
	await page.locator('[data-tab="tree"]').click()
	const tree = page.locator('[data-panel="tree"]')
	await expect(tree.locator('[role="treeitem"]').first()).toBeVisible({ timeout: 30_000 })
	// projeto › terreno › edifício › pavimento aparecem com os nomes do IFC
	await expect(tree).toContainText('Obra Exemplo')
	await expect(tree).toContainText('Pavimento 0')

	// clicar num pavimento seleciona os elementos dele
	await tree.getByRole('button', { name: 'Pavimento 0' }).first().click()
	await expect.poll(async () => Number(await attr(root, 'data-selected'))).toBeGreaterThan(0)

	// ocultar a seleção
	await page.locator('[data-tool="hide"]').click()
	await expect(root).toHaveAttribute('data-selected', '0')
	const eye = tree.locator('[data-action="toggle-visibility"]').first()
	await expect(eye).toHaveAttribute('aria-pressed', /true|false/)
	await page.locator('[data-tool="show-all"]').click()
	await expect(eye).toHaveAttribute('aria-pressed', 'true')

	// olho do ramo: oculta e mostra de novo
	await eye.click()
	await expect(eye).toHaveAttribute('aria-pressed', 'false')
	await eye.click()
	await expect(eye).toHaveAttribute('aria-pressed', 'true')

	// isolar: seleciona um pavimento e isola; o olho do projeto passa a "misto"
	await tree.getByRole('button', { name: 'Pavimento 0' }).first().click()
	await page.locator('[data-tool="isolate"]').click()
	await expect(tree.locator('.bimcde-tree__eye.is-mixed').first()).toBeVisible()
	await page.locator('[data-tool="show-all"]').click()
	await expect(tree.locator('.bimcde-tree__eye.is-mixed')).toHaveCount(0)
})

test('cortes: criar, mover, inverter e remover planos', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.arq])
	const canvas = page.locator('#bimcde-viewer canvas')
	await page.locator('[data-tab="sections"]').click()
	await expect(root).toHaveAttribute('data-clip-planes', '0')
	const before = await canvas.screenshot()

	await page.locator('[data-tool="section-add-y"]').click()
	await expect(root).toHaveAttribute('data-clip-planes', '1')
	await expect(page.locator('[data-section][data-axis="y"]')).toHaveCount(1)
	// mover o plano para o meio do modelo: metade do edifício some e a imagem muda
	await page.locator('[data-section] input[type="range"]').evaluate((input: HTMLInputElement) => {
		input.value = String(Number(input.min) + (Number(input.max) - Number(input.min)) * 0.45)
		input.dispatchEvent(new Event('input', { bubbles: true }))
	})
	await page.waitForTimeout(800)
	expect((await canvas.screenshot()).equals(before)).toBe(false)
	await page.screenshot({ path: `${SHOTS}/2.3-corte.png` })

	await page.locator('[data-section] input[type="checkbox"]').check()
	await page.locator('[data-tool="section-add-x"]').click()
	await expect(root).toHaveAttribute('data-clip-planes', '2')
	await page.locator('[data-tool="section-remove"]').first().click()
	await expect(root).toHaveAttribute('data-clip-planes', '1')
	await page.locator('[data-tool="section-clear"]').click()
	await expect(root).toHaveAttribute('data-clip-planes', '0')
})

test('medições: distância, área e volume', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.arq])
	await page.locator('[data-tool="measure-distance"]').click()
	await expect(root).toHaveAttribute('data-measure-mode', 'distance')
	const measures = page.locator('[data-panel="measure"]')
	await expect(measures).toBeVisible()
	// dois pontos acertados completam a medição
	await clickUntil(page, async () => (await attr(root, 'data-measurements')) === '1')
	await expect(measures.locator('[data-kind="distance"] [data-field="measure-value"]')).toHaveText(/^Distance: [\d.,]+ m$/)

	// área: três pontos e concluir
	await page.locator('[data-tool="measure-area"]').click()
	await expect(root).toHaveAttribute('data-measure-mode', 'area')
	const box = (await page.locator('#bimcde-viewer canvas').boundingBox())!
	// pontos espalhados em ordem fixa: os acertos consecutivos não ficam alinhados
	for (let n = 0; n < 64 && Number(await attr(root, 'data-measure-pending')) < 3; n++) {
		await page.mouse.click(box.x + (box.width * (((n * 5) % 8) + 1)) / 9, box.y + (box.height * (((n * 3) % 8) + 1)) / 9)
		await page.waitForTimeout(250)
	}
	expect(Number(await attr(root, 'data-measure-pending'))).toBeGreaterThanOrEqual(3)
	await page.locator('[data-tool="measure-finish"]').click()
	await expect(measures.locator('[data-kind="area"] [data-field="measure-value"]')).toHaveText(/^Area: [\d.,]+ m²$/)

	// volume dos itens selecionados (pela árvore)
	await page.locator('[data-tool="measure-area"]').click() // desliga a ferramenta
	await page.locator('[data-tab="tree"]').click()
	await page.locator('[data-panel="tree"]').getByRole('button', { name: 'Pavimento 0' }).first().click()
	await page.locator('[data-tool="measure-volume"]').click()
	await expect(measures.locator('[data-kind="volume"] [data-field="measure-value"]')).toHaveText(/^Volume: [\d.,]+ m³$/)
	await page.screenshot({ path: `${SHOTS}/2.3-medicao.png` })

	await page.locator('[data-tool="measure-clear"]').click()
	await expect(root).toHaveAttribute('data-measurements', '0')
})

test('navegação: enquadrar, vistas predefinidas e perspectiva/ortográfica', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.arq])
	const canvas = page.locator('#bimcde-viewer canvas')
	await page.waitForTimeout(2000)
	await page.screenshot({ path: `${SHOTS}/2.3-vista-inicial.png` })
	const initial = await canvas.screenshot()
	await page.locator('[data-tool="view"]').selectOption('top')
	await page.waitForTimeout(1500)
	const top = await canvas.screenshot()
	expect(top.equals(initial)).toBe(false)
	await page.locator('[data-tool="view"]').selectOption('iso')
	await page.waitForTimeout(1500)
	expect((await canvas.screenshot()).equals(top)).toBe(false)

	await expect(root).toHaveAttribute('data-projection', 'Perspective')
	await page.locator('[data-tool="projection"]').click()
	await expect(root).toHaveAttribute('data-projection', 'Orthographic')
	await page.locator('[data-tool="projection"]').click()
	await expect(root).toHaveAttribute('data-projection', 'Perspective')
	await page.locator('[data-tool="fit"]').click()
})

test('federação: lista só o que o usuário vê e carrega/descarrega vários modelos', async ({ page }) => {
	await login(page, 'arq1')
	const root = await openViewer(page, [ids.arq])
	await page.locator('[data-tab="models"]').click()
	const models = page.locator('[data-panel="models"]')
	// arq1 vê os dois modelos da própria equipe e não vê o da ELE
	await expect(models.locator('li[data-file-id]')).toHaveCount(2)
	await expect(models.locator(`li[data-file-id="${ids.ele}"]`)).toHaveCount(0)
	await expect(models.locator(`input[data-file-id="${ids.arq}"]`)).toBeChecked()
	await expect(models.locator(`input[data-file-id="${ids.arq2}"]`)).not.toBeChecked()

	await models.locator(`input[data-file-id="${ids.arq2}"]`).check()
	await expect(root).toHaveAttribute('data-models', '2', { timeout: 60_000 })
	await expect(models.locator(`input[data-file-id="${ids.arq2}"]`)).toBeChecked()
	await page.screenshot({ path: `${SHOTS}/2.3-federacao.png` })

	// a árvore passa a ter dois modelos
	await page.locator('[data-tab="tree"]').click()
	await expect(page.locator('[data-panel="tree"] ul[data-model]')).toHaveCount(2, { timeout: 30_000 })

	await page.locator('[data-tab="models"]').click()
	await models.locator(`input[data-file-id="${ids.arq}"]`).uncheck()
	await expect(root).toHaveAttribute('data-models', '1', { timeout: 30_000 })
})
