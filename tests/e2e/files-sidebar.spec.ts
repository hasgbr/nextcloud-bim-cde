import type { APIRequestContext } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, request as pwRequest, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { devPassword, login } from './helpers.ts'

/**
 * Etapa 1.8: aba "CDE" na barra lateral do Files. Cria a obra `E2E<hex>` por occ e a remove no fim
 * (dev/tools/e2e-cleanup.sh); nunca mexe em `Obra Legada`.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const WIP_DIR = `CDE/${CODE} – Em andamento – ELE`
const SHOTS = process.env.BIMCDE_SHOTS ?? ''
const PERSONAL = `e2e-ctx-${CODE}.txt`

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

/** PUT e devolve o fileid (cabeçalho OC-FileId). */
async function put(ctx: APIRequestContext, user: string, path: string): Promise<string> {
	const url = `/remote.php/dav/files/${user}/${path.split('/').map(encodeURIComponent).join('/')}`
	const res = await ctx.put(url, { data: 'conteúdo de teste' })
	expect(res.status()).toBeLessThan(300)
	const head = await ctx.fetch(url, { method: 'HEAD' })
	return String(head.headers()['oc-fileid']).replace(/^0+/, '').replace(/oc\w+$/, '')
}

/** Abre a lista de `dir` e a barra lateral ("Detalhes") do arquivo `name`. */
async function openDetails(page: Page, dir: string, name: string, detailsLabel = 'Detalhes'): Promise<void> {
	await page.goto(`/index.php/apps/files/?dir=${encodeURIComponent(dir)}`)
	const row = page.locator(`tr[data-cy-files-list-row-name="${name}"]`)
	await row.waitFor()
	await page.waitForLoadState('networkidle')
	await row.getByRole('button', { name: /Ações|Actions/ }).click()
	await page.getByText(detailsLabel, { exact: true }).first().click()
}

test.describe.configure({ mode: 'serial' })

let wipId = ''

test.beforeAll(async () => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E')
	occ('bimcde:member:add', CODE, 'ele1', 'team_member', '--team=ELE')
	occ('bimcde:member:add', CODE, 'arq1', 'reader')
	const ele = await dav('ele1')
	wipId = await put(ele, 'ele1', `${WIP_DIR}/plano.txt`)
	await put(ele, 'ele1', PERSONAL)
	await ele.dispose()
	const arq = await dav('arq1')
	await put(arq, 'arq1', PERSONAL)
	await arq.dispose()
})

test.afterAll(async () => {
	const ele = await dav('ele1')
	await ele.delete(`/remote.php/dav/files/ele1/${PERSONAL}`)
	await ele.dispose()
	const arq = await dav('arq1')
	await arq.delete(`/remote.php/dav/files/arq1/${PERSONAL}`)
	await arq.dispose()
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-criadores'], { encoding: 'utf8' })
})

test('ele1 (pt_BR) vê obra, área, equipe e papel de um arquivo do WIP', async ({ page }) => {
	await login(page, 'ele1')
	await openDetails(page, `/${WIP_DIR}`, 'plano.txt')
	await page.getByRole('tab', { name: 'CDE' }).click()
	const tab = page.locator('.bimcde-sidebar')
	await expect(tab).toContainText(CODE)
	await expect(tab).toContainText('Em andamento')
	await expect(tab).toContainText('ELE – Elétrica')
	await expect(tab).toContainText('Membro da equipe de tarefa')
	await expect(tab).toContainText('ler, alterar, excluir')
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/1.8-pt-sidebar.png` })
	}
	const r = await new AxeBuilder({ page }).include('.bimcde-sidebar').analyze()
	expect(r.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')).toEqual([])
})

test('arquivo pessoal mostra "Fora de obra CDE" (pt_BR)', async ({ page }) => {
	await login(page, 'ele1')
	await openDetails(page, '/', PERSONAL)
	await page.getByRole('tab', { name: 'CDE' }).click()
	await expect(page.locator('.bimcde-sidebar')).toContainText('Fora de obra CDE')
})

test('arq1 (en, leitor) recebe 404 para o WIP de outra equipe e vê a aba em inglês', async ({ page }) => {
	await login(page, 'arq1')
	// arq1 é leitor da obra: não enxerga o WIP da ELE, e a API responde 404 sem revelar nada
	const res = await page.request.get(`/ocs/v2.php/apps/bimcde/api/v1/files/${wipId}/context`, { headers: { 'OCS-APIRequest': 'true', Accept: 'application/json' } })
	expect(res.status()).toBe(404)
	await openDetails(page, '/', PERSONAL, 'Details')
	await page.getByRole('tab', { name: 'CDE' }).click()
	await expect(page.locator('.bimcde-sidebar')).toContainText('Outside a CDE project')
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/1.8-en-sidebar.png` })
	}
})
