/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { expect, test } from '@playwright/test'
import { login } from './helpers.ts'

test.describe('visualizador (etapa 2.1)', () => {
	test('abre sem violações de CSP, sem rede externa e com o worker e o WASM locais', async ({ page }) => {
		const problems: string[] = []
		const external: string[] = []
		page.on('console', (msg) => {
			// ruído do núcleo do Nextcloud, que não é do app: a prévia de um arquivo "recomendado" (recente) que
			// outro teste já apagou devolve 404 (aparece só quando a instância já tem histórico de arquivos)
			if (/core\/preview/.test(msg.location().url) || /recommendation preview/i.test(msg.text())) {
				return
			}
			if (msg.type() === 'error' || /content security policy|refused to/i.test(msg.text())) {
				problems.push(msg.text())
			}
		})
		page.on('pageerror', (err) => problems.push(String(err)))
		page.on('request', (req) => {
			const url = new URL(req.url())
			if (!['localhost', '127.0.0.1'].includes(url.hostname) && !['data:', 'blob:'].includes(url.protocol)) {
				external.push(req.url())
			}
		})

		await login(page, 'arq1')
		const response = await page.goto('/index.php/apps/bimcde/viewer')
		const csp = response?.headers()['content-security-policy'] ?? ''
		expect(csp).toContain("'wasm-unsafe-eval'")
		expect(csp).toMatch(/worker-src[^;]*blob:/)

		const root = page.locator('#bimcde-viewer')
		await expect(root).toHaveAttribute('data-state', 'ready', { timeout: 30_000 })
		await expect(root.locator('canvas')).toHaveCount(1)

		// O CSP permite compilar o WASM do web-ifc servido pelo app e iniciar um worker do mesmo
		// tipo do de fragments (as duas coisas falhariam com a CSP padrão do Nextcloud).
		const result = await page.evaluate(async () => {
			const state = JSON.parse(atob(document.getElementById('initial-state-bimcde-viewer')!.getAttribute('value')!)) as { assetBase: string }
			const wasm = await WebAssembly.instantiateStreaming(fetch(`${state.assetBase}/web-ifc/web-ifc.wasm`), {}).then(() => 'ok', (e: Error) => e.message)
			const worker = await new Promise<string>((resolve) => {
				const w = new Worker(`${state.assetBase}/fragments-worker.mjs`, { type: 'module' })
				w.onerror = (e) => resolve(`erro: ${e.message}`)
				setTimeout(() => resolve('ok'), 1500)
			})
			return { wasm, worker }
		})
		// o instantiate com imports vazios pode recusar por falta de imports, mas nunca por CSP
		expect(result.wasm).not.toMatch(/content security|wasm-eval|blocked/i)
		expect(result.worker).toBe('ok')

		expect(external, 'nenhuma requisição a hosts externos (unpkg etc.)').toEqual([])
		expect(problems).toEqual([])
	})

	test('sem login redireciona para a tela de login', async ({ page }) => {
		await page.goto('/index.php/apps/bimcde/viewer')
		await expect(page).toHaveURL(/\/login/)
	})

	test('o bundle principal não carrega three.js nem That Open', async ({ page }) => {
		const scripts: string[] = []
		page.on('response', (res) => {
			if (res.url().endsWith('.mjs')) {
				scripts.push(res.url())
			}
		})
		await login(page, 'arq1')
		await page.goto('/index.php/apps/bimcde/')
		await expect(page.getByRole('heading', { name: 'Common Data Environment' })).toBeVisible()
		expect(scripts.some((u) => u.includes('bimcde-viewer'))).toBe(false)
	})
})
