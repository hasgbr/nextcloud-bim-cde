/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login } from './helpers.ts'

/**
 * Etapa 5.8: plano de entregas pela interface. O administrador cadastra um entregável, importa uma planilha
 * (simulação e aplicação) e exporta; o líder de equipe vê só a sua equipe e não importa itens de outra.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const ID_A = `${CODE}-ARQ-ZZ-ZZ-M3-A-0001`
const ID_B = `${CODE}-ARQ-ZZ-ZZ-M3-A-0002`
const ID_E = `${CODE}-ELE-ZZ-ZZ-M3-A-0003`
let projectId = ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E entregas')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq_lider', 'team_lead', '--team=ARQ')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcde-e2e-none'], { encoding: 'utf8' })
})

test('o administrador cadastra um entregável', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/deliverables`)
	await expect(page.getByRole('heading', { name: /Plano de entregas|Delivery plan/ })).toBeVisible()
	await expect(page.locator('[data-cy="dl-table"]')).toHaveCount(0)
	await page.locator('[data-cy="dl-add"]').click()
	await page.locator('[data-cy="dl-form-id"]').fill(ID_A)
	await page.locator('[data-cy="dl-form-title"]').fill('Planta baixa')
	await page.locator('[data-cy="dl-form-milestone"]').fill('Estudo preliminar')
	await page.locator('[data-cy="dl-form-due"]').fill('2099-03-01')
	await page.locator('[data-cy="dl-form-save"]').click()
	const row = page.locator('[data-cy="dl-row"]')
	await expect(row).toHaveCount(1)
	await expect(row).toContainText(ID_A)
	await expect(row).toHaveAttribute('data-status', 'pending')
	// ID fora da convenção é recusado com a mensagem do servidor
	await page.locator('[data-cy="dl-add"]').click()
	await page.locator('[data-cy="dl-form-id"]').fill('nome-invalido')
	await page.locator('[data-cy="dl-form-title"]').fill('Qualquer')
	await page.locator('[data-cy="dl-form-save"]').click()
	await expect(page.getByRole('dialog')).toContainText(/convenção|convention/i)
})

test('importa uma planilha: simulação e aplicação', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/deliverables`)
	const csv = [
		'container_id;title;team;milestone;due_date;responsible;target_state',
		`${ID_A};Planta baixa revisada;ARQ;Estudo preliminar;15/03/2099;;Compartilhado`,
		`${ID_B};Corte AA;ARQ;Anteprojeto;2001-01-01;;Publicado`,
		`${ID_E};Quadro geral;ELE;Anteprojeto;2099-05-01;;`,
	].join('\r\n')
	await page.locator('[data-cy="dl-file"]').setInputFiles({ name: 'plano.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) })
	await expect(page.locator('[data-cy="dl-report"]')).toContainText(/Simulação|Simulation/)
	await expect(page.locator('[data-cy="dl-report-rows"] tr')).toHaveCount(3)
	await expect(page.locator('[data-cy="dl-row"]')).toHaveCount(1) // a simulação não grava
	await page.locator('[data-cy="dl-apply"]').click()
	await expect(page.locator('[data-cy="dl-row"]')).toHaveCount(3)
	await expect(page.locator('[data-cy="dl-row"][data-status="overdue"]')).toHaveCount(1)
	await expect(page.locator('[data-cy="dl-milestones"]')).toContainText('Anteprojeto')

	const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
	expect(results.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => v.id + ' ' + v.nodes.map((n) => n.html.slice(0, 120)).join(' | '))).toEqual([])
})

test('exporta CSV e XLSX', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/deliverables`)
	await expect(page.locator('[data-cy="dl-row"]')).toHaveCount(3)
	const [csv] = await Promise.all([page.waitForEvent('download'), page.locator('[data-cy="dl-export-csv"]').click()])
	expect(csv.suggestedFilename()).toBe(`${CODE}-MIDP.csv`)
	const [xlsx] = await Promise.all([page.waitForEvent('download'), page.locator('[data-cy="dl-export-xlsx"]').click()])
	expect(xlsx.suggestedFilename()).toBe(`${CODE}-MIDP.xlsx`)
})

test('o líder de equipe vê só a sua equipe', async ({ page }) => {
	await login(page, 'arq_lider')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/deliverables`)
	await expect(page.locator('[data-cy="dl-row"]')).toHaveCount(2)
	await expect(page.locator('[data-cy="dl-table"]')).not.toContainText(ID_E)
	await expect(page.locator('[data-cy="dl-edit"]')).toHaveCount(2)
})
