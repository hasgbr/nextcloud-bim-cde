/**
 * SPDX-FileCopyrightText: 2026 nextcloud-bim-cde contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
import { flushPromises, mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'

const push = vi.fn()
vi.mock('vue-router', async (importOriginal) => ({ ...(await importOriginal<Record<string, unknown>>()), useRouter: () => ({ push }) }))
vi.mock('@nextcloud/initial-state', () => ({
	loadState: () => ({ canCreate: true, templates: [{ id: 'iso-ptbr', teams: [{ code: 'ARQ', name: 'Arquitetura' }] }] }),
}))
vi.mock('@nextcloud/dialogs', () => ({ showSuccess: vi.fn(), showError: vi.fn() }))
const api = vi.hoisted(() => ({
	createProject: vi.fn(),
	addTeam: vi.fn(),
	addMember: vi.fn(),
	project: vi.fn(),
}))
vi.mock('../services/api.ts', () => ({ api, searchPrincipals: vi.fn(async () => []) }))

const { default: ProjectWizard } = await import('./ProjectWizard.vue')

/**
 * Botão pelo texto.
 *
 * @param w wrapper
 * @param text texto do botão
 */
function button(w: ReturnType<typeof mount>, text: string) {
	const b = w.findAll('button').find((x) => x.text() === text)
	if (!b) {
		throw new Error('botão ausente: ' + text)
	}
	return b
}

describe('ProjectWizard', () => {
	beforeEach(() => {
		vi.clearAllMocks()
	})

	it('só avança com código e nome válidos', async () => {
		const w = mount(ProjectWizard)
		const inputs = w.findAll('input')
		expect(button(w, 'Next').attributes('disabled')).toBeDefined()
		await inputs[0].setValue('x')
		await inputs[1].setValue('Obra Exemplo')
		// minúsculas viram maiúsculas, mas um caractere só é curto demais
		expect(button(w, 'Next').attributes('disabled')).toBeDefined()
		await inputs[0].setValue('obr-9')
		expect((inputs[0].element as HTMLInputElement).value).toBe('OBR-9')
		expect(button(w, 'Next').attributes('disabled')).toBeUndefined()
		await inputs[0].setValue('OBR 9')
		expect(button(w, 'Next').attributes('disabled')).toBeDefined()
	})

	it('cria a obra, a equipe extra e vai para a página dela', async () => {
		api.createProject.mockResolvedValue({ id: 7, code: 'OBR9', teams: [] })
		api.addTeam.mockResolvedValue({ id: 30, code: 'GEO' })
		api.project.mockResolvedValue({ id: 7, code: 'OBR9', name: 'Obra', teams: [{ id: 30, code: 'GEO', name: 'Geotecnia' }], roles: ['admin'] })
		const w = mount(ProjectWizard)
		const inputs = w.findAll('input')
		await inputs[0].setValue('OBR9')
		await inputs[1].setValue('Obra')
		await button(w, 'Next').trigger('submit')
		await w.find('form').trigger('submit') // estrutura
		expect(w.text()).toContain('ARQ – Arquitetura')
		const teamInputs = w.findAll('input')
		await teamInputs[0].setValue('GEO')
		await teamInputs[1].setValue('Geotecnia')
		await w.find('form').trigger('submit')
		expect(w.text()).toContain('GEO – Geotecnia')
		await button(w, 'Next').trigger('click') // equipes
		await button(w, 'Next').trigger('click') // membros
		await button(w, 'Create project').trigger('click')
		await flushPromises()
		expect(api.createProject).toHaveBeenCalledWith({ code: 'OBR9', name: 'Obra', template: 'iso-ptbr', description: undefined })
		expect(api.addTeam).toHaveBeenCalledWith(7, { code: 'GEO', name: 'Geotecnia', organization: undefined })
		expect(push).toHaveBeenCalledWith({ path: '/projects/7' })
	})
})
