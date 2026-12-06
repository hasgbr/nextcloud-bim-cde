/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import type { Locator, Page } from '@playwright/test'

import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login } from './helpers.ts'

/**
 * Etapa 5.2: aba "Nomes de arquivo" da obra. `gestor1` (administrador, pt_BR) confere nomes, edita a
 * convenção e importa a classificação; `arq1` (membro, en) vê tudo sem poder editar.
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
let projectId = ''

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

/** Campo do nome a conferir (nos dois idiomas). */
const probe = (page: Page): Locator => page.getByLabel(/^(Nome do arquivo|File name)$/)

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E nomes')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	projectId = /\|\s*(\d+)\s*\|\s*/.exec(occ('bimcde:project:list').split('\n').find((l) => l.includes(CODE)) ?? '')?.[1] ?? ''
	expect(projectId).not.toBe('')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE, 'bimcdee2e-naming'], { encoding: 'utf8' })
})

test('o administrador confere nomes, muda a convenção e importa a classificação', async ({ page }) => {
	await login(page, 'gestor1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/naming`)
	await expect(page.getByRole('heading', { name: 'Convenção de nomes de arquivo' })).toBeVisible()
	await expect(page.locator('[data-cy="naming-default"]')).toBeVisible()
	await expect(page.locator('[data-cy="naming-example"]')).toHaveText(`${CODE}-ZZ-ZZ-ZZ-DR-A-0000.ifc`)
	await expect(page.locator('[data-cy="naming-field"]')).toHaveCount(7)

	// nome válido e inválido, com a mensagem em português
	await probe(page).fill(`${CODE}-ARQ-ZZ-ZZ-M3-A-0001.ifc`)
	await page.locator('[data-cy="naming-check"]').click()
	await expect(page.locator('[data-cy="naming-ok"]')).toBeVisible()
	await probe(page).fill(`${CODE}-ARQ-ZZ-ZZ-XX-A-1.ifc`)
	await page.locator('[data-cy="naming-check"]').click()
	const problems = page.locator('[data-cy="naming-problems"]')
	await expect(problems).toContainText('Campo "Tipo"')
	await expect(problems).toContainText('Campo "Número"')

	// novo tipo aceito: acrescenta XX à lista do campo "type"
	const typeRow = page.locator('[data-cy="naming-field"]').nth(4)
	await typeRow.locator('[data-cy="naming-codes"]').fill('DR\nM2\nM3\nXX')
	await page.locator('[data-cy="naming-save"]').click()
	await expect(page.locator('[data-cy="naming-default"]')).toHaveCount(0)
	await probe(page).fill(`${CODE}-ARQ-ZZ-ZZ-XX-A-0001.ifc`)
	await page.locator('[data-cy="naming-check"]').click()
	await expect(page.locator('[data-cy="naming-ok"]')).toBeVisible()

	// classificação: importa um CSV e procura
	await page.locator('[data-cy="class-file"]').setInputFiles({
		name: 'classificacao.csv',
		mimeType: 'text/csv',
		buffer: Buffer.from('codigo;descricao\n21.01;Fundações rasas\n23.10;Estruturas de concreto\n', 'utf8'),
	})
	await expect(page.locator('[data-cy="class-count"]')).toContainText('2 itens')
	await page.getByLabel(/Buscar por código ou descrição|Search by code or description/).fill('concreto')
	await expect(page.locator('[data-cy="class-items"] li')).toHaveCount(1)
	await expect(page.locator('[data-cy="class-items"]')).toContainText('23.10')

	// um arquivo com defeito mostra a linha e não troca a tabela
	await page.locator('[data-cy="class-file"]').setInputFiles({ name: 'ruim.csv', mimeType: 'text/csv', buffer: Buffer.from('1;a\n1;b\n', 'utf8') })
	await expect(page.getByText('Linha 2')).toBeVisible()
	await expect(page.locator('[data-cy="class-count"]')).toContainText('2 itens')

	// acessibilidade: sem violações sérias ou críticas na tela de edição
	const axe = await new AxeBuilder({ page }).include('#content').analyze()
	expect(axe.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical').map((v) => v.id)).toEqual([])
})

test('um membro vê a convenção em inglês, sem poder editar', async ({ page }) => {
	await login(page, 'arq1')
	await page.goto(`/index.php/apps/bimcde/#/projects/${projectId}/naming`)
	await expect(page.getByRole('heading', { name: 'File name convention' })).toBeVisible()
	await expect(page.locator('[data-cy="naming-save"]')).toHaveCount(0)
	await expect(page.locator('[data-cy="class-file"]')).toHaveCount(0)
	await probe(page).fill(`${CODE}-ARQ-ZZ-ZZ-ZZ-A-0001.ifc`)
	await page.locator('[data-cy="naming-check"]').click()
	await expect(page.locator('[data-cy="naming-problems"]')).toContainText('Field "Type"')
	await expect(page.locator('[data-cy="class-count"]')).toContainText('2 items')
})
