import type { Page } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdtempSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { login } from './helpers.ts'

/**
 * Etapa 3.7: importar `.bcfzip` pela aba de apontamentos (política, relatório e lista atualizada).
 * Cria a obra `E2E<hex>` e a remove no fim (dev/tools/e2e-cleanup.sh).
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const SHOTS = process.env.BIMCDE_SHOTS ?? ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function createTopic(page: Page, title: string): Promise<void> {
	const token = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
	const res = await page.request.post(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}/topics`, {
		headers: { requesttoken: token },
		data: { title, topic_type: 'clash', description: 'Texto de exemplo' },
	})
	expect(res.status()).toBe(201)
}

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE], { encoding: 'utf8' })
})

test('importa um .bcfzip: pula os existentes e duplica quando pedido', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto('/index.php/apps/bimcde/')
	await createTopic(page, 'Colisão entre viga e eletroduto')
	await createTopic(page, 'Dúvida sobre o quadro')
	await page.getByText(CODE).first().click()
	await page.getByRole('link', { name: 'Issues', exact: true }).click()
	const list = page.locator('[data-cy="issue-list"]')
	await expect(list.getByRole('link', { name: 'Dúvida sobre o quadro' })).toBeVisible()

	const dir = mkdtempSync(join(tmpdir(), 'bcfimp-'))
	const [download] = await Promise.all([page.waitForEvent('download'), page.locator('[data-cy="export-bcf-30"]').click()])
	const file = join(dir, download.suggestedFilename())
	await download.saveAs(file)

	// 1) política "pular": tudo já existe
	await page.locator('[data-cy="import-bcf"]').click()
	await page.locator('[data-cy="import-file"]').setInputFiles(file)
	await page.locator('[data-cy="import-run"]').click()
	const report = page.locator('[data-cy="import-report"]')
	await expect(report).toContainText('2 skipped')
	await expect(report).toContainText('0 failed')
	await page.locator('[data-cy="import-close"]').click()

	// 2) política "importar de novo": a lista passa a ter 4 apontamentos
	await page.locator('[data-cy="import-bcf"]').click()
	await page.locator('[data-cy="import-file"]').setInputFiles(file)
	await page.getByText('Import it again as a new issue').click()
	await page.locator('[data-cy="import-run"]').click()
	await expect(report).toContainText('2 imported again')
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/3.7-importar.png` })
	}
	await page.locator('[data-cy="import-close"]').click()
	await expect(list.getByRole('link', { name: 'Dúvida sobre o quadro' })).toHaveCount(2)

	// 3) arquivo que não é BCF: erro claro, sem criar nada
	await page.locator('[data-cy="import-bcf"]').click()
	await page.locator('[data-cy="import-file"]').setInputFiles({ name: 'x.bcfzip', mimeType: 'application/zip', buffer: Buffer.from('isto nao e um zip') })
	await page.locator('[data-cy="import-run"]').click()
	await expect(page.locator('[data-cy="import-form"]')).toContainText('This is not a valid .bcfzip file.')
})
