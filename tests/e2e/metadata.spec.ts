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
 * Etapa 5.9: troca de metadados pela interface. Todo membro do fluxo exporta o registro; só o administrador
 * importa, com simulação antes de aplicar. Sem contêineres, o registro sai só com o cabeçalho (o fluxo de
 * revisão já é coberto pelos testes de servidor), e a importação mostra o erro de contêiner inexistente.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
let projectId = ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E metadados')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'leitor1', 'reader')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcde-e2e-none'], { encoding: 'utf8' })
})

test('o administrador exporta CSV e XLSX', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/metadata`)
	await expect(page.getByRole('heading', { name: /Troca de metadados|Metadata exchange/ })).toBeVisible()
	const [csv] = await Promise.all([page.waitForEvent('download'), page.locator('[data-cy="meta-export-csv"]').click()])
	expect(csv.suggestedFilename()).toBe(`${CODE}-registry.csv`)
	const path = await csv.path()
	expect(readFileSync(path, 'utf8')).toContain('Código de adequação')
	const [xlsx] = await Promise.all([page.waitForEvent('download'), page.locator('[data-cy="meta-export-xlsx"]').click()])
	expect(xlsx.suggestedFilename()).toBe(`${CODE}-registry.xlsx`)
})

test('a importação mostra o erro na simulação e não oferece aplicar', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/metadata`)
	const csv = ['container_id;title', `${CODE}-ARQ-ZZ-ZZ-M3-A-0001;Novo título`].join('\r\n')
	await page.locator('[data-cy="meta-file"]').setInputFiles({ name: 'registro.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) })
	await expect(page.locator('[data-cy="meta-report"]')).toContainText(/Simulação|Simulation/)
	await expect(page.locator('[data-cy="meta-report-rows"]')).toContainText(`${CODE}-ARQ-ZZ-ZZ-M3-A-0001`)
	await expect(page.locator('[data-cy="meta-apply"]')).toHaveCount(0)

	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => v.id + ' ' + v.nodes.map((n) => n.html.slice(0, 120)).join(' | '))).toEqual([])
})

test('o membro exporta mas não vê a importação; o leitor não vê a aba', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/metadata`)
	await expect(page.locator('[data-cy="meta-export-csv"]')).toBeVisible()
	await expect(page.locator('[data-cy="meta-file"]')).toHaveCount(0)
	await page.context().clearCookies()
	await login(page, 'leitor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}`)
	await expect(page.getByRole('link', { name: /Metadados|Metadata/ })).toHaveCount(0)
})
