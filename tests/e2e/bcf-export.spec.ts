import type { Page } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { mkdtempSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { login } from './helpers.ts'

/**
 * Etapa 3.6: exportar `.bcfzip` pela aba de apontamentos. O arquivo baixado é aberto com `unzip`.
 * Cria a obra `E2E<hex>` e a remove no fim (dev/tools/e2e-cleanup.sh).
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const SHOTS = process.env.BIMCDE_SHOTS ?? ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

/** Cria um apontamento pela API interna (sessão + token), como a interface faz. */
async function createTopic(page: Page, title: string, type: string): Promise<void> {
	const token = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
	const res = await page.request.post(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}/topics`, {
		headers: { requesttoken: token },
		data: { title, topic_type: type, description: 'Texto de exemplo' },
	})
	expect(res.status()).toBe(201)
}

function unzipList(file: string): string[] {
	return execFileSync('unzip', ['-Z1', file], { encoding: 'utf8' }).split('\n').filter(Boolean)
}

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE], { encoding: 'utf8' })
})

test('exporta os apontamentos em BCF 3.0 e 2.1 pela aba', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto('/index.php/apps/bimcde/')
	await createTopic(page, 'Colisão entre viga e eletroduto', 'clash')
	await createTopic(page, 'Dúvida sobre o quadro', 'question')
	await page.getByText(CODE).first().click()
	await page.getByRole('link', { name: 'Issues', exact: true }).click()
	await expect(page.locator('[data-cy="issue-list"]').getByRole('link', { name: 'Dúvida sobre o quadro' })).toBeVisible()

	const dir = mkdtempSync(join(tmpdir(), 'bcfexp-'))
	for (const [version, selector] of [['3.0', 'export-bcf-30'], ['2.1', 'export-bcf-21']] as const) {
		const [download] = await Promise.all([
			page.waitForEvent('download'),
			page.locator(`[data-cy="${selector}"]`).click(),
		])
		expect(download.suggestedFilename()).toBe(`${CODE}-issues-${version}.bcfzip`)
		const file = join(dir, download.suggestedFilename())
		await download.saveAs(file)
		const names = unzipList(file)
		expect(names).toContain('bcf.version')
		expect(names).toContain('project.bcfp')
		expect(names.filter((n) => n.endsWith('/markup.bcf'))).toHaveLength(2)
		expect(names.includes('extensions.xml')).toBe(version === '3.0')
		const markups = names.filter((n) => n.endsWith('/markup.bcf'))
		const text = markups.map((n) => execFileSync('unzip', ['-p', file, n], { encoding: 'utf8' })).join('\n')
		expect(text).toContain('Colisão entre viga e eletroduto')
		expect(text).toContain('Dúvida sobre o quadro')
	}
	writeFileSync(join(dir, 'done'), '')
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/3.6-exportar.png` })
	}
})
