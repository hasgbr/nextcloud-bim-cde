import type { Page } from '@playwright/test'

/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import AxeBuilder from '@axe-core/playwright'
import { expect, test } from '@playwright/test'
import { execFileSync } from 'node:child_process'
import { login } from './helpers.ts'

/**
 * Etapa 3.3: apontamentos na interface (lista, quadro, detalhe, comentários com menção).
 * Cria a obra `E2E<hex>` e a remove no fim (dev/tools/e2e-cleanup.sh).
 */
const CODE = 'E2E' + Math.random().toString(16).slice(2, 6).toUpperCase()
const SHOTS = process.env.BIMCDE_SHOTS ?? ''
const TITLE = 'Colisão entre viga e eletroduto'

function occ(...args: string[]): string {
	return execFileSync('sudo', ['-n', 'dev/occ', ...args], { encoding: 'utf8' })
}

async function shot(page: Page, name: string): Promise<void> {
	if (SHOTS !== '') {
		await page.screenshot({ path: `${SHOTS}/3.3-${name}.png`, fullPage: false })
	}
}

async function serious(page: Page): Promise<unknown[]> {
	const r = await new AxeBuilder({ page }).include('#content').analyze()
	return r.violations.filter((v) => v.impact === 'serious' || v.impact === 'critical')
}

/** Abre a aba de apontamentos da obra pela lista de obras. */
async function openIssues(page: Page, user: string, tab: string): Promise<void> {
	await login(page, user)
	await page.goto('/index.php/apps/bimcde/')
	await page.getByText(CODE).first().click()
	await page.getByRole('link', { name: tab, exact: true }).click()
}

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
	occ('bimcde:project:create', CODE, 'Obra de teste E2E')
	occ('bimcde:member:add', CODE, 'arq1', 'team_member', '--team=ARQ')
	occ('bimcde:member:add', CODE, 'ele1', 'team_member', '--team=ELE')
	occ('bimcde:member:add', CODE, 'leitor1', 'reader')
	occ('bimcde:member:add', CODE, 'gestor1', 'admin')
})

test.afterAll(() => {
	execFileSync('sudo', ['-n', 'dev/tools/e2e-cleanup.sh', CODE], { encoding: 'utf8' })
})

test('arq1 (en) cria um apontamento atribuído a ele1 e vê na lista e no quadro', async ({ page }) => {
	await openIssues(page, 'arq1', 'Issues')
	await expect(page.getByText('No issues')).toBeVisible()
	await page.getByTestId('new-issue').or(page.locator('[data-cy="new-issue"]')).click()
	const form = page.locator('[data-cy="new-issue-form"]')
	await form.getByLabel('Title').fill(TITLE)
	await form.getByLabel('Description').fill('Viga V12 cruza o eletroduto E3 no eixo B.')
	await form.getByLabel('Assignee').click()
	// a lista do NcSelect vai para o <body>, fora do diálogo (aria-hidden): seletor CSS em vez de getByRole
	await page.locator('[role="option"]', { hasText: 'Eletricista Exemplo' }).first().click()
	await shot(page, 'en-new')
	await form.getByRole('button', { name: 'Create issue' }).click()
	// o detalhe abre sozinho
	await expect(page.getByRole('heading', { name: TITLE })).toBeVisible()
	await expect(page.getByText(`${CODE}-0001`).first()).toBeVisible()
	await shot(page, 'en-detail')
	// fecha pelo botão do diálogo: o Escape depende de o foco já estar dentro dele (falhou no CI)
	await page.getByRole('dialog').getByRole('button', { name: 'Close' }).first().click()
	await expect(page.getByRole('dialog')).toHaveCount(0)
	await expect(page.locator('[data-cy="issue-list"]').getByRole('link', { name: TITLE })).toBeVisible()
	expect(await serious(page)).toEqual([])

	await page.locator('[data-cy="view-board"]').click()
	const card = page.locator('[data-cy="issue-board"] article', { hasText: TITLE })
	await expect(card).toBeVisible()
	await shot(page, 'en-board')
	// arq1 é o autor: pode mover o cartão
	await card.getByRole('combobox').selectOption({ label: 'In progress' })
	await expect(page.locator('section[aria-label="In progress"]').getByRole('link', { name: TITLE })).toBeVisible()
})

test('ele1 (pt_BR), responsável, comenta com menção e só muda o status', async ({ page }) => {
	await openIssues(page, 'ele1', 'Apontamentos')
	await page.getByRole('link', { name: TITLE }).click()
	await expect(page.getByRole('heading', { name: TITLE })).toBeVisible()
	// o responsável não edita o título nem a descrição
	const dialog = page.getByRole('dialog', { name: 'Apontamento' })
	await expect(dialog.getByLabel('Título', { exact: true })).toHaveCount(0)
	await expect(dialog.getByLabel('Situação', { exact: true })).toBeEnabled()
	await expect(dialog.getByLabel('Prioridade', { exact: true })).toBeDisabled()

	const editor = page.getByRole('textbox', { name: /Adicionar um comentário/ })
	await editor.click()
	await editor.pressSequentially('Vou ajustar o traçado, @arq1 pode confirmar? <b>urgente</b>')
	await page.getByRole('button', { name: 'Publicar comentário' }).click()
	const comment = page.locator('[data-cy="comment"]').first()
	await expect(comment).toContainText('Vou ajustar o traçado')
	await expect(comment).toContainText('<b>urgente</b>') // HTML continua texto
	await expect(comment.locator('b')).toHaveCount(0)
	await shot(page, 'pt-comment')

	await dialog.getByLabel('Situação', { exact: true }).click()
	await page.locator('[role="option"]', { hasText: 'Resolvido' }).first().click()
	await dialog.getByRole('button', { name: 'Salvar alterações' }).click()
	// o histórico fica recolhido: confere as linhas sem abrir
	await expect(dialog.locator('details li', { hasText: 'Eletricista Exemplo' }).filter({ hasText: 'alterou o status (Em andamento → Resolvido)' })).toHaveCount(1)
	expect(await serious(page)).toEqual([])
})

test('leitor1 não vê a aba e a API recusa', async ({ page }) => {
	await login(page, 'leitor1')
	await page.goto('/index.php/apps/bimcde/')
	await page.getByText(CODE).first().click()
	await expect(page.getByRole('link', { name: /Equipes|Teams/ })).toBeVisible()
	await expect(page.getByRole('link', { name: /Apontamentos|Issues/ })).toHaveCount(0)
	const token = await page.evaluate(() => (window as unknown as { OC: { requestToken: string } }).OC.requestToken)
	const res = await page.request.get(`/index.php/apps/bimcde/bcf/3.0/projects/${CODE}/topics`, { headers: { requesttoken: token } })
	expect(res.status()).toBe(403)
})
