/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { readFileSync } from 'node:fs'
import { login } from './helpers.ts'

/**
 * Etapa 5.10: trilha de auditoria encadeada pela interface. O administrador confere a integridade, baixa a
 * trilha assinada (JSON com selo) e o relatório de participação de um membro; o integrante comum não vê a aba.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
let projectId = ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E auditoria')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcde-e2e-none'], { encoding: 'utf8' })
})

test('o administrador verifica a integridade e baixa a trilha assinada', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/audit`)
	await expect(page.getByRole('heading', { name: /^(Auditoria|Audit trail)$/ })).toBeVisible()
	await page.locator('[data-cy="audit-verify"]').click()
	await expect(page.locator('[data-cy="audit-verify-ok"]')).toBeVisible()
	await expect(page.locator('[data-cy="audit-verify-fail"]')).toHaveCount(0)
	// cartão de integridade dos arquivos: a obra de teste ainda não tem contêiner, então o job (ou o occ) não rodou
	// ou rodou sem problemas; em nenhum dos dois casos há alerta
	await expect(page.getByRole('heading', { name: /^(Integridade dos arquivos|File integrity)$/ })).toBeVisible()
	await expect(page.locator('[data-cy="integrity-fail"]')).toHaveCount(0)

	const [file] = await Promise.all([page.waitForEvent('download'), page.locator('[data-cy="audit-export-signed"]').click()])
	expect(file.suggestedFilename()).toBe(`${CODE}-audit-trail.json`)
	const doc = JSON.parse(readFileSync(await file.path(), 'utf8'))
	expect(doc.format).toBe('bimcde-audit-trail')
	expect(doc.seal).toMatch(/^[0-9a-f]{64}$/)
	expect(doc.count).toBeGreaterThan(0)
	expect(doc.entries).toHaveLength(doc.count)

	// o arquivo baixado confere no servidor
	const out = occ('bimcde:audit:verify', '--file=' + (await file.path()))
	expect(out).toMatch(/registros|records/)

	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => v.id + ' ' + v.nodes.map((n) => n.html.slice(0, 120)).join(' | '))).toEqual([])
})

test('o administrador baixa o relatório de participação de um membro', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/members`)
	const row = page.getByRole('row').filter({ hasText: 'arq1' })
	const [csv] = await Promise.all([page.waitForEvent('download'), row.locator('[data-cy="member-report"]').click()])
	expect(csv.suggestedFilename()).toContain(`${CODE}-participation-arq1`)
	expect(readFileSync(await csv.path(), 'utf8')).toContain('member.added')
})

test('o integrante comum não vê a aba de auditoria nem os relatórios', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/members`)
	await expect(page.locator('[data-cy="member-report"]')).toHaveCount(0)
	await expect(page.getByRole('link', { name: /Auditoria|Audit/ })).toHaveCount(0)
})
